<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class BranchPortalReader
{
    public function __construct(private readonly BranchManager $branchManager)
    {
    }

    /**
     * Return all valid branches configured for read-only portal search.
     *
     * @return array<int, array{key:string,name:string,prefix:string,url:string,is_current:bool}>
     */
    public function branches(): array
    {
        return $this->branchManager->branches();
    }

    /**
     * Read store contact & address settings for all available branches.
     *
     * @return array<int, array{key:string,name:string,is_current:bool,address:string,hotline:string,hours:string,map_url:string}>
     */
    public function storeLocations(): array
    {
        $locations = [];

        foreach ($this->branches() as $branch) {
            $connectionName = $this->resolveReadConnectionName($branch);

            if ($connectionName === null) {
                continue;
            }

            $storeInfo = $this->readStoreInfo($connectionName);

            $locations[] = [
                'key' => $branch['key'],
                'name' => $branch['name'],
                'is_current' => $branch['is_current'],
                ...$storeInfo,
            ];
        }

        return $locations;
    }

    /**
     * Search a normalized phone number across all configured branches (read-only).
     * Matches ALL supplier records sharing that phone number and returns only
     * current-month unpaid amounts and non-expired active stock.
     *
     * @return array<int, array{
     *     branch_key:string,
     *     branch_name:string,
     *     is_current:bool,
     *     available:bool,
     *     supplier:object|null,
     *     inventory_summaries:Collection<int, array<string, mixed>>,
     *     discount_rate:float,
     *     has_paid_current_month:bool,
     *     total_products:int,
     *     total_stock:int,
     *     total_sold:int,
     *     total_revenue:float,
     *     total_unpaid_amount:float,
     *     store_info:array{address:string,hotline:string,hours:string,map_url:string}
     * }>
     */
    public function searchByPhone(string $normalizedPhone): array
    {
        $results = [];

        foreach ($this->branches() as $branch) {
            $connectionName = $this->resolveReadConnectionName($branch);

            if ($connectionName === null) {
                $results[] = [
                    'branch_key' => $branch['key'],
                    'branch_name' => $branch['name'],
                    'is_current' => $branch['is_current'],
                    'available' => false,
                    'supplier' => null,
                    'inventory_summaries' => collect(),
                    'discount_rate' => 0.0,
                    'has_paid_current_month' => false,
                    'total_products' => 0,
                    'total_stock' => 0,
                    'total_sold' => 0,
                    'total_revenue' => 0.0,
                    'total_unpaid_amount' => 0.0,
                    'store_info' => $this->defaultStoreInfo(),
                ];
                continue;
            }

            $connection = DB::connection($connectionName);
            $matchedSuppliers = $this->resolveSuppliers($connection, $normalizedPhone);
            $primarySupplier = $matchedSuppliers->first();

            $summaryResult = $matchedSuppliers->isNotEmpty()
                ? $this->buildSummariesForSuppliers($connection, $connectionName, $matchedSuppliers)
                : [
                    'summaries' => collect(),
                    'discount_rate' => 0.0,
                    'has_paid_current_month' => false,
                    'total_products' => 0,
                    'total_stock' => 0,
                    'total_sold' => 0,
                    'total_revenue' => 0.0,
                    'total_unpaid_amount' => 0.0,
                ];

            $results[] = [
                'branch_key' => $branch['key'],
                'branch_name' => $branch['name'],
                'is_current' => $branch['is_current'],
                'available' => true,
                'supplier' => $primarySupplier,
                'inventory_summaries' => $summaryResult['summaries'],
                'discount_rate' => $summaryResult['discount_rate'],
                'has_paid_current_month' => $summaryResult['has_paid_current_month'],
                'total_products' => $summaryResult['total_products'],
                'total_stock' => $summaryResult['total_stock'],
                'total_sold' => $summaryResult['total_sold'],
                'total_revenue' => $summaryResult['total_revenue'],
                'total_unpaid_amount' => $summaryResult['total_unpaid_amount'],
                'store_info' => $this->readStoreInfo($connectionName),
            ];
        }

        return $results;
    }

    /**
     * Resolve a read-only connection name pointing to the same physical database
     * with the target branch table prefix, verifying required tables exist.
     *
     * @param  array{key:string,name:string,prefix:string,url?:string,is_current:bool}  $branch
     */
    private function resolveReadConnectionName(array $branch): ?string
    {
        return $this->branchManager->resolveConnectionName($branch, ['suppliers', 'consignment_notes', 'products']);
    }

    /**
     * Find all active supplier records whose phone matches the searched phone number,
     * tolerating spaces, tabs, NBSP, punctuation, and +84/0 prefixes. Ordered newest-first.
     *
     * @return Collection<int, object>
     */
    private function resolveSuppliers(ConnectionInterface $connection, string $normalizedPhone): Collection
    {
        $targetCanonical = $this->canonicalVietnamPhone($normalizedPhone);

        if ($targetCanonical === '') {
            return collect();
        }

        $query = $connection->table('suppliers')
            ->whereNull('deleted_at')
            ->whereNotNull('phone')
            ->orderByDesc('id');

        // Narrow SQL candidates using wildcard-separated trailing digits so spaces/dots/dashes
        // inside the last 4 digits (e.g. "0901 234 567") still match cleanly.
        $suffixLength = min(4, strlen($targetCanonical));
        if ($suffixLength >= 3) {
            $suffix = substr($targetCanonical, -$suffixLength);
            $likePattern = '%'.implode('%', str_split($suffix)).'%';
            $query->where('phone', 'like', $likePattern);
        }

        return $query
            ->get(['id', 'public_id', 'name', 'phone', 'type'])
            ->filter(function (object $supplier) use ($targetCanonical): bool {
                $candidateDigits = preg_replace('/\D+/', '', (string) ($supplier->phone ?? '')) ?? '';

                return $this->canonicalVietnamPhone($candidateDigits) === $targetCanonical;
            })
            ->values();
    }

    private function canonicalVietnamPhone(string $digits): string
    {
        $digits = preg_replace('/\D+/', '', $digits) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '84') && strlen($digits) >= 10) {
            return '0'.substr($digits, 2);
        }

        return $digits;
    }

    /**
     * Aggregate current-month unpaid sales & non-expired active stock across all matched supplier records.
     *
     * @param  Collection<int, object>  $suppliers
     * @return array{
     *     summaries:Collection<int, array<string, mixed>>,
     *     discount_rate:float,
     *     has_paid_current_month:bool,
     *     total_products:int,
     *     total_stock:int,
     *     total_sold:int,
     *     total_revenue:float,
     *     total_unpaid_amount:float
     * }
     */
    private function buildSummariesForSuppliers(ConnectionInterface $connection, string $connectionName, Collection $suppliers): array
    {
        $allSummaries = collect();
        $hasPaidAny = false;
        $totalProducts = 0;
        $totalStock = 0;
        $totalSold = 0;
        $totalRevenue = 0.0;
        $totalUnpaidAmount = 0.0;
        $primaryDiscountRate = 0.0;

        foreach ($suppliers as $index => $supplier) {
            $single = $this->buildInventorySummaries($connection, $connectionName, $supplier);

            if ($index === 0) {
                $primaryDiscountRate = $single['discount_rate'];
            }

            if ($single['has_paid_current_month']) {
                $hasPaidAny = true;
            }

            $allSummaries = $allSummaries->concat($single['summaries']);
            $totalProducts += $single['total_products'];
            $totalStock += $single['total_stock'];
            $totalSold += $single['total_sold'];
            $totalRevenue += $single['total_revenue'];
            $totalUnpaidAmount += $single['total_unpaid_amount'];
        }

        return [
            'summaries' => $allSummaries
                ->sortByDesc(fn (array $row): string => $row['sort_key'] ?? '')
                ->values(),
            'discount_rate' => $primaryDiscountRate,
            'has_paid_current_month' => $hasPaidAny,
            'total_products' => $totalProducts,
            'total_stock' => $totalStock,
            'total_sold' => $totalSold,
            'total_revenue' => round($totalRevenue, 2),
            'total_unpaid_amount' => round($totalUnpaidAmount, 2),
        ];
    }

    /**
     * Build current-month unpaid sales & active (non-expired) inventory summaries per consignment round
     * for a single supplier record — matching SupplierPaymentController's exact sales & payment logic
     * while hiding expired consignment rounds that have no current-month unpaid sales.
     *
     * @return array{
     *     summaries:Collection<int, array<string, mixed>>,
     *     discount_rate:float,
     *     has_paid_current_month:bool,
     *     total_products:int,
     *     total_stock:int,
     *     total_sold:int,
     *     total_revenue:float,
     *     total_unpaid_amount:float
     * }
     */
    private function buildInventorySummaries(ConnectionInterface $connection, string $connectionName, object $supplier): array
    {
        $supplierId = (int) $supplier->id;
        $supplierType = (string) ($supplier->type ?? '');
        $tracksExpiry = ! in_array($supplierType, Supplier::NO_CONSIGNMENT_EXPIRY_TYPES, true);
        $now = Carbon::now();
        $today = $now->copy()->startOfDay();
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $monthEnd = $now->copy()->endOfMonth()->endOfDay();

        $discountRate = $this->readSupplierDiscountRate($connectionName, $supplierType);
        $latestPaidAt = $this->resolveCurrentMonthPaidAt($connection, $connectionName, $supplierId, $monthStart, $monthEnd);
        $hasPaidCurrentMonth = $latestPaidAt !== null;

        // Include soft-deleted consignment notes so products whose consignment note was deleted
        // still map cleanly to their sent_date (matching Product::consignmentNote()->withTrashed()).
        $consignments = $connection->table('consignment_notes')
            ->where('supplier_id', $supplierId)
            ->orderBy('sent_date')
            ->orderBy('id')
            ->get(['id', 'sent_date']);

        $roundByConsignment = [];
        $sentDateByConsignment = [];
        $rounds = collect();
        $currentRound = 0;
        $previousSentDate = null;

        foreach ($consignments as $consignment) {
            $sentDate = Carbon::parse($consignment->sent_date)->startOfDay();
            $sentDateByConsignment[$consignment->id] = $sentDate;
            $isConsignmentExpired = $tracksExpiry
                && $today->greaterThan($sentDate->copy()->addDays(Product::CONSIGNMENT_TERM_DAYS));

            if ($previousSentDate === null || $previousSentDate->diffInDays($sentDate) > 15) {
                $currentRound++;
            }

            $roundByConsignment[$consignment->id] = $currentRound;
            $round = $rounds->get($currentRound, [
                'round' => $currentRound,
                'first_sent_date' => $sentDate,
                'last_sent_date' => $sentDate,
                'first_active_sent_date' => null,
                'products' => collect(),
            ]);
            $round['last_sent_date'] = $sentDate;
            if (! $isConsignmentExpired && $round['first_active_sent_date'] === null) {
                $round['first_active_sent_date'] = $sentDate;
            }
            $rounds->put($currentRound, $round);
            $previousSentDate = $sentDate;
        }

        // Fetch current-month unpaid sales directly via products.supplier_id (including soft-deleted products)
        // so unpaid totals ALWAYS match SupplierPaymentController::index() / buildSummary().
        $salesByProduct = collect();
        if (
            Schema::connection($connectionName)->hasTable('sale_items')
            && Schema::connection($connectionName)->hasTable('sales')
        ) {
            $grammar = $connection->getQueryGrammar();
            $saleCompletedAtCol = $grammar->wrap('sales.completed_at');
            $saleCreatedAtCol = $grammar->wrap('sales.created_at');
            $saleItemProductIdCol = $grammar->wrap('sale_items.product_id');
            $saleItemQtyCol = $grammar->wrap('sale_items.quantity');
            $saleItemLineTotalCol = $grammar->wrap('sale_items.line_total');

            $salesQuery = $connection->table('sale_items')
                ->join('products', 'sale_items.product_id', '=', 'products.id')
                ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                ->where('products.supplier_id', $supplierId)
                ->whereBetween(
                    DB::raw("COALESCE({$saleCompletedAtCol}, {$saleCreatedAtCol})"),
                    [$monthStart->toDateTimeString(), $monthEnd->toDateTimeString()]
                );

            if ($latestPaidAt !== null) {
                $salesQuery->where(
                    DB::raw("COALESCE({$saleCompletedAtCol}, {$saleCreatedAtCol})"),
                    '>',
                    $latestPaidAt->toDateTimeString()
                );
            }

            $salesByProduct = $salesQuery
                ->groupBy('sale_items.product_id')
                ->selectRaw("{$saleItemProductIdCol} as product_id, SUM({$saleItemQtyCol}) as sold_quantity, SUM({$saleItemLineTotalCol}) as total_revenue")
                ->get()
                ->keyBy('product_id');
        }

        $soldProductIds = $salesByProduct->keys()->map(fn ($id): int => (int) $id)->all();

        // Fetch all products that either have active stock OR have current-month unpaid sales
        $rawProducts = $connection->table('products')
            ->where('supplier_id', $supplierId)
            ->where(function ($query) use ($soldProductIds): void {
                $query->where(function ($activeStock): void {
                    $activeStock->whereNull('deleted_at')
                        ->whereNull('returned_at')
                        ->where('quantity', '>', 0);
                });

                if ($soldProductIds !== []) {
                    $query->orWhereIn('id', $soldProductIds);
                }
            })
            ->orderBy('id')
            ->get(['id', 'consignment_note_id', 'quantity', 'returned_at', 'deleted_at']);

        $products = $rawProducts
            ->map(function (object $product) use ($salesByProduct, $sentDateByConsignment, $tracksExpiry, $today): object {
                $salesRow = $salesByProduct->get($product->id);
                $product->sold_quantity = (int) ($salesRow->sold_quantity ?? 0);
                $product->revenue = (float) ($salesRow->total_revenue ?? 0);

                $sentDate = $sentDateByConsignment[$product->consignment_note_id] ?? null;
                $isConsignmentExpired = $tracksExpiry
                    && $sentDate !== null
                    && $today->greaterThan($sentDate->copy()->addDays(Product::CONSIGNMENT_TERM_DAYS));

                // Expired consignment stock can no longer be sold and must not appear as active stock on the portal
                $isActiveStock = $product->deleted_at === null
                    && $product->returned_at === null
                    && ! $isConsignmentExpired;
                $product->stock_quantity = $isActiveStock ? max(0, (int) $product->quantity) : 0;

                return $product;
            })
            ->filter(fn (object $product): bool => $product->stock_quantity > 0 || $product->sold_quantity > 0 || $product->revenue > 0)
            ->values();

        $orphanProducts = collect();
        foreach ($products as $product) {
            $roundNumber = $roundByConsignment[$product->consignment_note_id] ?? null;

            if ($roundNumber === null || ! $rounds->has($roundNumber)) {
                $orphanProducts->push($product);
                continue;
            }

            $round = $rounds->get($roundNumber);
            $round['products']->push($product);
            $rounds->put($roundNumber, $round);
        }

        $summaries = $rounds
            ->map(function (array $round) use ($today, $tracksExpiry, $discountRate): array {
                $firstSentDate = $round['first_sent_date'];
                $lastSentDate = $round['last_sent_date'];
                $referenceSentDate = $round['first_active_sent_date'] ?? $firstSentDate;
                $storageDays = $today->greaterThanOrEqualTo($referenceSentDate) ? $referenceSentDate->diffInDays($today) : 0;
                $expiry = $this->resolveExpiryMeta($referenceSentDate, $today, $tracksExpiry, false);

                $grossRevenue = (float) $round['products']->sum('revenue');
                $discountAmount = round($grossRevenue * $discountRate / 100, 2);
                $unpaidAmount = max(0.0, round($grossRevenue - $discountAmount, 2));
                $isExpiredRound = $tracksExpiry && $round['first_active_sent_date'] === null;

                return [
                    'round' => $round['round'],
                    'round_label' => 'Lần ký gửi '.$round['round'],
                    'sent_date_label' => $firstSentDate->isSameDay($lastSentDate)
                        ? $firstSentDate->format('d/m/Y')
                        : $firstSentDate->format('d/m/Y').' - '.$lastSentDate->format('d/m/Y'),
                    'sort_key' => $lastSentDate->format('Y-m-d').'-'.str_pad((string) $round['round'], 6, '0', STR_PAD_LEFT),
                    'storage_days' => $storageDays,
                    'storage_label' => $storageDays.' ngày',
                    'due_date_label' => $expiry['due_date_label'],
                    'expiry_label' => $expiry['expiry_label'],
                    'expiry_tone' => $expiry['expiry_tone'],
                    'is_expired' => $isExpiredRound,
                    'product_count' => $round['products']->count(),
                    'stock_quantity' => (int) $round['products']->sum('stock_quantity'),
                    'sold_quantity' => (int) $round['products']->sum('sold_quantity'),
                    'total_revenue' => $grossRevenue,
                    'unpaid_amount' => $unpaidAmount,
                ];
            })
            // Hide expired consignment rounds completely unless they still carry current-month unpaid money
            ->filter(fn (array $round): bool => (! $round['is_expired'] && $round['stock_quantity'] > 0) || $round['sold_quantity'] > 0 || $round['unpaid_amount'] > 0)
            ->values();

        if ($orphanProducts->isNotEmpty()) {
            $orphanGross = (float) $orphanProducts->sum('revenue');
            $orphanDiscount = round($orphanGross * $discountRate / 100, 2);
            $orphanUnpaid = max(0.0, round($orphanGross - $orphanDiscount, 2));

            $summaries->push([
                'round' => null,
                'round_label' => 'Đơn bán tháng '.$now->format('m/Y'),
                'sent_date_label' => 'Tháng '.$now->format('m/Y'),
                'sort_key' => $now->format('Y-m-d').'-999999',
                'storage_days' => 0,
                'storage_label' => '---',
                'due_date_label' => null,
                'expiry_label' => $tracksExpiry ? '---' : 'Không có hạn',
                'expiry_tone' => 'gray',
                'is_expired' => false,
                'product_count' => $orphanProducts->count(),
                'stock_quantity' => (int) $orphanProducts->sum('stock_quantity'),
                'sold_quantity' => (int) $orphanProducts->sum('sold_quantity'),
                'total_revenue' => $orphanGross,
                'unpaid_amount' => $orphanUnpaid,
            ]);
        }

        $supplierGrossTotal = (float) $products->sum('revenue');
        $supplierDiscountAmount = round($supplierGrossTotal * $discountRate / 100, 2);
        $supplierUnpaidTotal = max(0.0, round($supplierGrossTotal - $supplierDiscountAmount, 2));

        return [
            'summaries' => $summaries->sortByDesc('sort_key')->values(),
            'discount_rate' => $discountRate,
            'has_paid_current_month' => $hasPaidCurrentMonth,
            'total_products' => $products->count(),
            'total_stock' => (int) $products->sum('stock_quantity'),
            'total_sold' => (int) $products->sum('sold_quantity'),
            'total_revenue' => round($supplierGrossTotal, 2),
            'total_unpaid_amount' => $supplierUnpaidTotal,
        ];
    }

    private function resolveCurrentMonthPaidAt(
        ConnectionInterface $connection,
        string $connectionName,
        int $supplierId,
        Carbon $monthStart,
        Carbon $monthEnd
    ): ?Carbon {
        try {
            if (! Schema::connection($connectionName)->hasTable('supplier_payments')) {
                return null;
            }

            // Match SupplierPaymentController::index() exact period rule so paid status stays 100% in sync
            $paidAt = $connection->table('supplier_payments')
                ->where('supplier_id', $supplierId)
                ->whereNotNull('paid_at')
                ->whereDate('period_from', '>=', $monthStart->toDateString())
                ->whereDate('period_to', '<=', $monthEnd->toDateString())
                ->max('paid_at');

            return $paidAt !== null ? Carbon::parse($paidAt) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function readSupplierDiscountRate(string $connectionName, string $supplierType): float
    {
        if ($supplierType === '') {
            return 0.0;
        }

        try {
            if (! Schema::connection($connectionName)->hasTable('settings')) {
                return 0.0;
            }

            $value = DB::connection($connectionName)
                ->table('settings')
                ->where('key', "supplier_discount_{$supplierType}")
                ->value('value');

            return max(0.0, min(100.0, (float) ($value ?? 0)));
        } catch (Throwable) {
            return 0.0;
        }
    }

    /**
     * @return array{due_date_label:?string,expiry_label:string,expiry_tone:string}
     */
    private function resolveExpiryMeta(Carbon $sentDate, Carbon $today, bool $tracksExpiry, bool $isReturned): array
    {
        if ($isReturned) {
            return [
                'due_date_label' => null,
                'expiry_label' => 'Đã trả',
                'expiry_tone' => 'gray',
            ];
        }

        if (! $tracksExpiry) {
            return [
                'due_date_label' => null,
                'expiry_label' => 'Không có hạn',
                'expiry_tone' => 'gray',
            ];
        }

        $dueDate = $sentDate->copy()->addDays(Product::CONSIGNMENT_TERM_DAYS);
        $dueDateLabel = $dueDate->format('d/m/Y');
        $diff = $today->diffInDays($dueDate);

        if ($today->greaterThan($dueDate)) {
            return [
                'due_date_label' => $dueDateLabel,
                'expiry_label' => 'Quá hạn '.$diff.' ngày',
                'expiry_tone' => 'danger',
            ];
        }

        if ($diff === 0) {
            return [
                'due_date_label' => $dueDateLabel,
                'expiry_label' => 'Hết hạn hôm nay',
                'expiry_tone' => 'warning',
            ];
        }

        if ($diff <= Product::CONSIGNMENT_WARNING_DAYS) {
            return [
                'due_date_label' => $dueDateLabel,
                'expiry_label' => 'Còn '.$diff.' ngày',
                'expiry_tone' => 'warning',
            ];
        }

        return [
            'due_date_label' => $dueDateLabel,
            'expiry_label' => 'Còn '.$diff.' ngày',
            'expiry_tone' => 'success',
        ];
    }

    /**
     * @return array{address:string,hotline:string,hours:string,map_url:string}
     */
    private function readStoreInfo(string $connectionName): array
    {
        $defaults = $this->defaultStoreInfo();

        try {
            if (! Schema::connection($connectionName)->hasTable('settings')) {
                return $defaults;
            }

            $rows = DB::connection($connectionName)
                ->table('settings')
                ->whereIn('key', ['store_address', 'store_hotline', 'store_hours', 'store_map_url'])
                ->pluck('value', 'key');

            return [
                'address' => filled($rows->get('store_address')) ? (string) $rows->get('store_address') : $defaults['address'],
                'hotline' => filled($rows->get('store_hotline')) ? (string) $rows->get('store_hotline') : $defaults['hotline'],
                'hours' => filled($rows->get('store_hours')) ? (string) $rows->get('store_hours') : $defaults['hours'],
                'map_url' => filled($rows->get('store_map_url')) ? (string) $rows->get('store_map_url') : '',
            ];
        } catch (Throwable) {
            return $defaults;
        }
    }

    /**
     * @return array{address:string,hotline:string,hours:string,map_url:string}
     */
    private function defaultStoreInfo(): array
    {
        return [
            'address' => 'Địa chỉ cửa hàng đang được cập nhật',
            'hotline' => 'Liên hệ trực tiếp cửa hàng để được hỗ trợ',
            'hours' => '08:30 - 21:00 mỗi ngày',
            'map_url' => '',
        ];
    }
}
