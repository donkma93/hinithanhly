<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\BranchManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SalesController extends Controller
{
    public function __construct(private readonly BranchManager $branchManager)
    {
    }

    public function index(): View|RedirectResponse
    {
        $availableBranches = $this->branchManager->availableBranches(['products', 'sales', 'sale_items']);

        $salesBranches = array_map(function (array $branch): array {
            $bank = $this->branchManager->readBankSettings($branch['connection'], $branch['is_current']);

            return [
                'key' => $branch['key'],
                'name' => $branch['name'],
                'is_current' => $branch['is_current'],
                'bank_configured' => $bank['configured'],
                'bank_name' => $bank['bank_name'],
                'account_number' => $bank['account_number'],
            ];
        }, $availableBranches);

        $currentBranch = $this->branchManager->currentBranch();

        return view('sales', [
            'salesBranches' => $salesBranches,
            'isMultiBranch' => count($salesBranches) > 1,
            'currentBranchKey' => $currentBranch['key'],
            'currentBranchName' => $currentBranch['name'],
            'canManageSettings' => auth()->user()?->can('settings.manage') ?? false,
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $queryText = trim($request->string('query')->toString());

        if ($queryText === '') {
            return response()->json([
                'items' => [],
            ]);
        }

        $normalizedQuery = preg_replace('/\s+/', '', $queryText) ?? $queryText;
        $requestedBranch = strtolower(trim((string) $request->input('branch', 'all')));

        [$branchFromCode, $cleanCode] = $this->extractBranchPrefixFromCode($normalizedQuery);
        $targetBranches = $this->resolveTargetBranches($branchFromCode ?? $requestedBranch);

        if ($cleanCode === '' || $targetBranches === []) {
            return response()->json([
                'items' => [],
            ]);
        }

        $items = [];

        foreach ($targetBranches as $branch) {
            $products = Product::on($branch['connection'])
                ->select(['id', 'public_id', 'category_id', 'supplier_id', 'name', 'sale_price', 'quantity', 'image_path', 'returned_at'])
                ->with([
                    'supplier:id,public_id,name',
                    'category:id,public_id,name',
                ])
                ->sellable()
                ->where(function ($query) use ($cleanCode): void {
                    $query->where('public_id', $cleanCode);

                    if ($this->isExactIntegerKey($cleanCode)) {
                        $query->orWhere('id', (int) $cleanCode);
                    }
                })
                ->orderByDesc('id')
                ->limit(8)
                ->get();

            foreach ($products as $product) {
                $items[] = $this->formatSearchProduct($product, $branch);
            }
        }

        return response()->json([
            'items' => array_slice($items, 0, 12),
        ]);
    }

    public function lookup(Request $request, string $code): JsonResponse
    {
        $requestedBranch = strtolower(trim((string) $request->input('branch', 'all')));
        [$branchFromCode, $cleanCode] = $this->extractBranchPrefixFromCode($code);

        $targetBranches = $this->resolveTargetBranches($branchFromCode ?? $requestedBranch);

        if ($targetBranches === []) {
            return response()->json([
                'message' => 'Không tìm thấy cơ sở phù hợp.',
            ], 404);
        }

        $matches = [];
        foreach ($targetBranches as $branch) {
            $product = $this->findProductByCodeOnConnection($branch['connection'], $cleanCode);
            if ($product !== null) {
                $matches[] = [
                    'branch' => $branch,
                    'product' => $product,
                ];
            }
        }

        if ($matches === []) {
            return response()->json([
                'message' => 'Không tìm thấy sản phẩm phù hợp.',
            ], 404);
        }

        if (count($matches) === 1) {
            return $this->buildSingleLookupResponse($matches[0]['product'], $matches[0]['branch']);
        }

        // Multiple branches have a product matching this exact code.
        // Prefer active sellable in-stock products; if only one is sellable with stock, pick it automatically.
        $sellableInStock = array_values(array_filter(
            $matches,
            fn (array $match): bool => $match['product']->isSellable() && (int) $match['product']->quantity > 0
        ));

        if (count($sellableInStock) === 1) {
            return $this->buildSingleLookupResponse($sellableInStock[0]['product'], $sellableInStock[0]['branch']);
        }

        $candidates = $sellableInStock !== [] ? $sellableInStock : $matches;
        $formattedMatches = array_map(function (array $match): array {
            /** @var Product $product */
            $product = $match['product'];
            $product->loadMissing([
                'category:id,public_id,name',
                'supplier:id,public_id,name',
            ]);

            return $this->formatLookupProduct($product, $match['branch']);
        }, $candidates);

        return response()->json([
            'ambiguous' => true,
            'message' => 'Mã sản phẩm này tồn tại ở nhiều cơ sở. Vui lòng chọn đúng cơ sở bên dưới.',
            'matches' => $formattedMatches,
        ]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.branch_key' => ['nullable', 'string', 'max:50'],
            'payment_method' => ['required', 'in:cash,transfer'],
            'payment_token' => ['nullable', 'string'],
        ]);

        $normalizedItems = $this->normalizeCheckoutItems($data['items']);
        if ($normalizedItems instanceof JsonResponse) {
            return $normalizedItems;
        }

        $items = $normalizedItems;
        $paymentMethod = $data['payment_method'];
        $paymentToken = $data['payment_token'] ?? null;
        $branchReferences = [];
        $matchedPaymentToken = null;

        // Read (do not pull yet) so a failed checkout attempt never burns the token.
        // If the token expired, was evicted from cache, or lagged behind a rapid cart edit,
        // proceed gracefully without blocking checkout (transfer reference simply stays null).
        if (is_string($paymentToken) && $paymentToken !== '') {
            try {
                $cached = Cache::get("sales.payment.{$paymentToken}");
            } catch (\Throwable) {
                $cached = null;
            }

            if (is_array($cached) && isset($cached['items']) && $cached['items'] === $items) {
                $matchedPaymentToken = $paymentToken;

                if (isset($cached['branch_references']) && is_array($cached['branch_references'])) {
                    $branchReferences = $cached['branch_references'];
                } elseif (isset($cached['reference'])) {
                    $defaultKey = $this->branchManager->currentBranch()['key'];
                    $branchReferences[$defaultKey] = $cached['reference'];
                }
            }
        }

        $groupedByBranch = $this->groupItemsByBranch($items);
        $availableMap = collect($this->branchManager->availableBranches(['products', 'sales', 'sale_items']))
            ->keyBy('key');

        foreach (array_keys($groupedByBranch) as $branchKey) {
            if (! $availableMap->has($branchKey)) {
                return response()->json(['message' => "Cơ sở '{$branchKey}' không khả dụng hoặc chưa khởi tạo dữ liệu."], 422);
            }
        }

        // Start transactions across unique underlying PDOs in deterministic branch order
        $startedConnections = [];
        $seenPdoIds = [];

        try {
            foreach (array_keys($groupedByBranch) as $branchKey) {
                $conn = DB::connection($availableMap->get($branchKey)['connection']);
                $pdoId = spl_object_id($conn->getPdo());

                if (! isset($seenPdoIds[$pdoId])) {
                    $conn->beginTransaction();
                    $seenPdoIds[$pdoId] = true;
                    $startedConnections[] = $conn;
                }
            }

            $createdSales = [];
            $pendingAudits = [];
            $authUser = auth()->user();

            foreach ($groupedByBranch as $branchKey => $branchItems) {
                $branch = $availableMap->get($branchKey);
                $connName = $branch['connection'];
                $conn = DB::connection($connName);

                $branchProductIds = array_values(array_unique(array_column($branchItems, 'id')));
                $lockedProducts = Product::on($connName)
                    ->with([
                        'supplier:id,type',
                        'consignmentNote:id,sent_date',
                    ])
                    ->whereIn('id', $branchProductIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $payloadItems = [];
                $total = 0;

                foreach ($branchItems as $item) {
                    /** @var Product|null $product */
                    $product = $lockedProducts->get($item['id']);

                    if (! $product) {
                        $this->rollbackConnections($startedConnections);

                        return response()->json(['message' => "Sản phẩm ID {$item['id']} ({$branch['name']}) không tồn tại."], 422);
                    }

                    if ($product->isReturned() || $product->isConsignmentExpired()) {
                        $this->rollbackConnections($startedConnections);

                        return response()->json(['message' => "Sản phẩm {$product->name} đã hết hạn ký gửi hoặc đã trả cho người gửi. Không thể bán trên hệ thống."], 422);
                    }

                    $qty = (int) $item['quantity'];

                    if ($product->quantity < $qty) {
                        $this->rollbackConnections($startedConnections);

                        return response()->json(['message' => "Sản phẩm {$product->name} không đủ tồn kho."], 422);
                    }

                    $product->quantity = $product->quantity - $qty;
                    $product->save();

                    $lineTotal = (float) $product->sale_price * $qty;
                    $total += $lineTotal;

                    $safePublicId = mb_substr(
                        filled($product->public_id) ? (string) $product->public_id : (string) $product->id,
                        0,
                        26
                    );
                    $safeName = mb_substr(
                        filled($product->name) ? (string) $product->name : 'SP #'.$product->id,
                        0,
                        255
                    );

                    $payloadItems[] = [
                        'id' => $product->id,
                        'public_id' => $safePublicId,
                        'public_id_display' => filled($product->public_id) ? $product->public_id_display : (string) $product->id,
                        'name' => $safeName,
                        'quantity' => $qty,
                        'unit_price' => (float) $product->sale_price,
                        'line_total' => (float) $lineTotal,
                    ];
                }

                $branchUserId = $this->branchManager->resolveBranchUserId($conn, $authUser);
                $paymentReference = $paymentMethod === 'transfer' ? ($branchReferences[$branchKey] ?? null) : null;

                $sale = Sale::on($connName)->create([
                    'user_id' => $branchUserId,
                    'payment_method' => $paymentMethod,
                    'payment_reference' => $paymentReference,
                    'total_amount' => $total,
                    'items_count' => count($payloadItems),
                    'completed_at' => now(),
                ]);

                foreach ($payloadItems as $payloadItem) {
                    SaleItem::on($connName)->create([
                        'sale_id' => $sale->id,
                        'product_id' => $payloadItem['id'],
                        'product_public_id' => $payloadItem['public_id'],
                        'product_name' => $payloadItem['name'],
                        'quantity' => $payloadItem['quantity'],
                        'unit_price' => $payloadItem['unit_price'],
                        'line_total' => $payloadItem['line_total'],
                    ]);
                }

                $saleIndex = count($createdSales);
                $createdSales[] = [
                    'branch_key' => $branch['key'],
                    'branch_name' => $branch['name'],
                    'audit_id' => null,
                    'sale_id' => $sale->id,
                    'sale_public_id' => $sale->public_id,
                    'total_amount' => (float) $total,
                    'payment_method' => $sale->payment_method,
                    'payment_reference' => $sale->payment_reference,
                ];

                $pendingAudits[] = [
                    'sale_index' => $saleIndex,
                    'connection' => $connName,
                    'user_id' => $branchUserId,
                    'payload' => [
                        'branch_key' => $branch['key'],
                        'branch_name' => $branch['name'],
                        'cashier_name' => $authUser?->name,
                        'cashier_email' => $authUser?->email,
                        'sale_id' => $sale->id,
                        'sale_public_id' => $sale->public_id,
                        'payment_method' => $paymentMethod,
                        'payment_reference' => $sale->payment_reference,
                        'items' => $payloadItems,
                        'total' => $total,
                    ],
                ];
            }

            foreach ($startedConnections as $conn) {
                $conn->commit();
            }

            // Persist audit logs outside the sales transaction so a log-table or payload-size
            // error on large multi-item orders can never roll back a completed checkout.
            foreach ($pendingAudits as $auditEntry) {
                try {
                    $audit = AuditLog::on($auditEntry['connection'])->create([
                        'user_id' => $auditEntry['user_id'],
                        'action' => 'sales.checkout',
                        'method' => $request->method(),
                        'route_name' => 'sales.checkout',
                        'path' => $request->path(),
                        'status_code' => 200,
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                        'payload' => $auditEntry['payload'],
                    ]);
                    $createdSales[$auditEntry['sale_index']]['audit_id'] = $audit->id;
                } catch (\Throwable $auditException) {
                    try {
                        $compactPayload = $auditEntry['payload'];
                        $compactItems = $compactPayload['items'] ?? [];
                        $compactPayload['items'] = [
                            'truncated' => true,
                            'lines_count' => count($compactItems),
                            'total_quantity' => array_sum(array_column($compactItems, 'quantity')),
                        ];
                        $audit = AuditLog::on($auditEntry['connection'])->create([
                            'user_id' => $auditEntry['user_id'],
                            'action' => 'sales.checkout',
                            'method' => $request->method(),
                            'route_name' => 'sales.checkout',
                            'path' => $request->path(),
                            'status_code' => 200,
                            'ip_address' => $request->ip(),
                            'user_agent' => $request->userAgent(),
                            'payload' => $compactPayload,
                        ]);
                        $createdSales[$auditEntry['sale_index']]['audit_id'] = $audit->id;
                    } catch (\Throwable $fallbackException) {
                        Log::warning('Sales checkout audit log skipped', [
                            'message' => $fallbackException->getMessage(),
                            'original_message' => $auditException->getMessage(),
                            'sale_id' => $createdSales[$auditEntry['sale_index']]['sale_id'] ?? null,
                        ]);
                    }
                }
            }

            if ($matchedPaymentToken !== null) {
                try {
                    Cache::forget("sales.payment.{$matchedPaymentToken}");
                } catch (\Throwable) {
                    // Non-fatal: sale is already committed
                }
            }

            $firstSale = $createdSales[0];
            $branchNames = array_column($createdSales, 'branch_name');
            $message = count($createdSales) > 1
                ? 'Đã chốt '.count($createdSales).' hóa đơn theo từng cơ sở ('.implode(', ', $branchNames).').'
                : 'Chốt hoá đơn thành công.';

            return response()->json([
                'message' => $message,
                'audit_id' => $firstSale['audit_id'],
                'sale_id' => $firstSale['sale_id'],
                'sale_public_id' => $firstSale['sale_public_id'],
                'payment_method' => $firstSale['payment_method'],
                'sales' => $createdSales,
            ]);
        } catch (\Throwable $e) {
            $this->rollbackConnections($startedConnections);
            report($e);
            Log::error('Sales checkout failed', [
                'message' => $e->getMessage(),
                'items_count' => count($items),
                'payment_method' => $paymentMethod,
                'exception' => $e,
            ]);

            $errorId = $request->attributes->get('system_error_uuid');
            $userMessage = $errorId
                ? "Lỗi khi chốt hoá đơn (Mã lỗi: {$errorId}). Vui lòng thử lại."
                : 'Lỗi khi chốt hoá đơn. Vui lòng thử lại.';

            return response()->json([
                'message' => $userMessage,
                'error_id' => $errorId,
            ], 500);
        }
    }

    /**
     * Create VietQR payment payload(s) per branch for bank transfer and cache the payload
     * until the cashier confirms checkout.
     */
    public function createPayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.branch_key' => ['nullable', 'string', 'max:50'],
        ]);

        $normalizedItems = $this->normalizeCheckoutItems($data['items']);
        if ($normalizedItems instanceof JsonResponse) {
            return $normalizedItems;
        }

        $bundle = $this->buildPaymentBundle($normalizedItems);
        if ($bundle instanceof JsonResponse) {
            return $bundle;
        }

        $firstPayment = $bundle['payments'][0];

        return response()->json([
            'qr_url' => $firstPayment['qr_url'],
            'payload' => $firstPayment['payload'],
            'bank_name' => $firstPayment['bank_name'],
            'account_number' => $firstPayment['account_number'],
            'account_name' => $firstPayment['account_name'],
            'payment_content' => $firstPayment['payment_content'],
            'payment_reference' => $firstPayment['payment_reference'],
            'payment_token' => $bundle['token'],
            'total' => (float) $bundle['grand_total'],
            'payments' => $bundle['payments'],
        ]);
    }

    /**
     * Render a printable invoice containing itemized quantities, total amount, and VietQR
     * transfer code(s) matching the finalized cart before completing checkout.
     */
    public function printInvoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.branch_key' => ['nullable', 'string', 'max:50'],
            'payment_token' => ['nullable', 'string', 'max:100'],
        ]);

        $normalizedItems = $this->normalizeCheckoutItems($data['items']);
        if ($normalizedItems instanceof JsonResponse) {
            return $normalizedItems;
        }

        $bundle = $this->buildPaymentBundle($normalizedItems, $data['payment_token'] ?? null);
        if ($bundle instanceof JsonResponse) {
            return $bundle;
        }

        $printedAt = now();
        $isMultiBranch = count($this->branchManager->availableBranches(['products', 'sales', 'sale_items'])) > 1;
        $firstBranchInvoice = $bundle['branch_invoices'][0];

        $html = view('sales-invoice-print', [
            'storeName' => config('app.name', 'COHANKYGUI'),
            'storeInfo' => $firstBranchInvoice['store_info'],
            'printedAt' => $printedAt->format('d/m/Y H:i'),
            'cashierName' => auth()->user()?->name,
            'isMultiBranch' => $isMultiBranch,
            'hasMultipleBranchesInCart' => count($bundle['branch_invoices']) > 1,
            'branchInvoices' => $bundle['branch_invoices'],
            'payments' => $bundle['payments'],
            'totalQuantity' => $bundle['total_quantity'],
            'grandTotal' => $bundle['grand_total'],
        ])->render();

        return response()->json([
            'html' => $html,
            'payment_token' => $bundle['token'],
            'total' => (float) $bundle['grand_total'],
            'total_quantity' => (int) $bundle['total_quantity'],
            'printed_at' => $printedAt->format('d/m/Y H:i'),
            'payments' => $bundle['payments'],
        ]);
    }

    /**
     * Validate cart items, compute totals & VietQR payloads per branch, and cache the payment token.
     *
     * @param  array<int, array{branch_key:string,id:int,quantity:int}>  $items
     * @return array{
     *     token:string,
     *     grand_total:float,
     *     total_quantity:int,
     *     payments:array<int, array<string, mixed>>,
     *     branch_invoices:array<int, array<string, mixed>>
     * }|JsonResponse
     */
    private function buildPaymentBundle(array $items, ?string $existingToken = null): array|JsonResponse
    {
        $groupedByBranch = $this->groupItemsByBranch($items);
        $availableMap = collect($this->branchManager->availableBranches(['products', 'sales', 'sale_items']))
            ->keyBy('key');

        $reusableCached = null;
        if (is_string($existingToken) && $existingToken !== '') {
            try {
                $cached = Cache::get("sales.payment.{$existingToken}");
            } catch (\Throwable) {
                $cached = null;
            }

            if (is_array($cached) && ($cached['items'] ?? null) === $items) {
                $reusableCached = $cached;
            }
        }

        $payments = [];
        $branchInvoices = [];
        $branchReferences = [];
        $branchContents = [];
        $grandTotal = 0.0;
        $totalQuantity = 0;

        foreach ($groupedByBranch as $branchKey => $branchItems) {
            if (! $availableMap->has($branchKey)) {
                return response()->json([
                    'message' => "Cơ sở '{$branchKey}' không khả dụng hoặc chưa khởi tạo dữ liệu.",
                ], 422);
            }

            $branch = $availableMap->get($branchKey);
            $connName = $branch['connection'];

            $branchProductIds = array_values(array_unique(array_column($branchItems, 'id')));
            $branchProducts = Product::on($connName)
                ->with([
                    'supplier:id,type',
                    'consignmentNote:id,sent_date',
                ])
                ->whereIn('id', $branchProductIds)
                ->get()
                ->keyBy('id');

            $branchTotal = 0.0;
            $branchUnits = 0;
            $lineItems = [];

            foreach ($branchItems as $item) {
                /** @var Product|null $product */
                $product = $branchProducts->get($item['id']);
                if (! $product || $product->isReturned() || $product->isConsignmentExpired()) {
                    return response()->json([
                        'message' => $product
                            ? "Sản phẩm {$product->name} đã hết hạn ký gửi hoặc đã trả cho người gửi. Không thể bán trên hệ thống."
                            : "Sản phẩm ID {$item['id']} ({$branch['name']}) không tồn tại hoặc không còn bán được.",
                    ], 422);
                }

                $qty = (int) $item['quantity'];

                if ($product->quantity < $qty) {
                    return response()->json([
                        'message' => "Sản phẩm {$product->name} không đủ tồn kho.",
                    ], 422);
                }

                $unitPrice = (float) $product->sale_price;
                $lineTotal = $unitPrice * $qty;
                $branchTotal += $lineTotal;
                $branchUnits += $qty;

                $lineItems[] = [
                    'id' => $product->id,
                    'public_id' => filled($product->public_id) ? (string) $product->public_id : (string) $product->id,
                    'public_id_display' => filled($product->public_id) ? $product->public_id_display : (string) $product->id,
                    'name' => filled($product->name) ? (string) $product->name : 'SP #'.$product->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }

            if ($branchTotal <= 0) {
                return response()->json([
                    'message' => "Số tiền thanh toán tại {$branch['name']} phải lớn hơn 0.",
                ], 422);
            }

            $bank = $this->branchManager->readBankSettings($connName, $branch['is_current']);

            if (! $bank['configured']) {
                return response()->json([
                    'message' => "Vui lòng cấu hình đầy đủ ngân hàng, số tài khoản và tên chủ tài khoản cho {$branch['name']} trong phần Cài đặt.",
                    'missing_bank_branch' => $branch['key'],
                    'missing_bank_branch_name' => $branch['name'],
                ], 422);
            }

            $cachedRef = is_array($reusableCached['branch_references'] ?? null)
                ? ($reusableCached['branch_references'][$branchKey] ?? null)
                : null;
            $cachedContent = is_array($reusableCached['branch_contents'] ?? null)
                ? ($reusableCached['branch_contents'][$branchKey] ?? null)
                : null;

            if (is_string($cachedRef) && $cachedRef !== '') {
                $paymentReference = $cachedRef;
                $paymentContent = (is_string($cachedContent) && $cachedContent !== '')
                    ? $cachedContent
                    : 'COHANKYGUI '.str_replace('-', ' ', $paymentReference);
            } else {
                $shortCode = date('ymd').strtoupper(Str::random(5));
                $branchTag = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $branch['key']) ?: 'CS');
                $paymentReference = "{$branchTag}-{$shortCode}";
                $paymentContent = "COHANKYGUI {$branchTag} {$shortCode}";
            }

            $qrUrl = sprintf(
                'https://img.vietqr.io/image/%s-%s-compact2.png?amount=%s&addInfo=%s&accountName=%s',
                rawurlencode($bank['bank_code']),
                rawurlencode($bank['account_number']),
                rawurlencode((string) (int) round($branchTotal)),
                rawurlencode($paymentContent),
                rawurlencode($bank['account_name'])
            );

            $payload = "Cơ sở: {$branch['name']}\nNgân hàng: {$bank['bank_name']}\nSố tài khoản: {$bank['account_number']}\nChủ tài khoản: {$bank['account_name']}\nSố tiền: ".number_format($branchTotal, 0, ',', '.')." ₫\nNội dung: {$paymentContent}";

            $branchReferences[$branchKey] = $paymentReference;
            $branchContents[$branchKey] = $paymentContent;
            $grandTotal += $branchTotal;
            $totalQuantity += $branchUnits;

            $paymentEntry = [
                'branch_key' => $branch['key'],
                'branch_name' => $branch['name'],
                'bank_code' => $bank['bank_code'],
                'bank_name' => $bank['bank_name'],
                'account_number' => $bank['account_number'],
                'account_name' => $bank['account_name'],
                'amount' => (float) $branchTotal,
                'amount_text' => number_format($branchTotal, 0, ',', '.').' ₫',
                'items_count' => $branchUnits,
                'payment_reference' => $paymentReference,
                'payment_content' => $paymentContent,
                'qr_url' => $qrUrl,
                'payload' => $payload,
            ];

            $payments[] = $paymentEntry;
            $branchInvoices[] = [
                'branch_key' => $branch['key'],
                'branch_name' => $branch['name'],
                'items' => $lineItems,
                'items_count' => $branchUnits,
                'subtotal' => (float) $branchTotal,
                'payment' => $paymentEntry,
                'store_info' => $this->readBranchStoreInfo($connName),
            ];
        }

        $token = $reusableCached !== null ? $existingToken : Str::random(24);
        $firstPayment = $payments[0];

        try {
            Cache::put("sales.payment.{$token}", [
                'items' => $items,
                'total' => $grandTotal,
                'reference' => $firstPayment['payment_reference'],
                'branch_references' => $branchReferences,
                'branch_contents' => $branchContents,
            ], now()->addMinutes(30));
        } catch (\Throwable $cacheException) {
            Log::warning('Sales payment cache write skipped', [
                'message' => $cacheException->getMessage(),
            ]);
        }

        return [
            'token' => $token,
            'grand_total' => $grandTotal,
            'total_quantity' => $totalQuantity,
            'payments' => $payments,
            'branch_invoices' => $branchInvoices,
        ];
    }

    /**
     * @return array{address:string,hotline:string}
     */
    private function readBranchStoreInfo(string $connectionName): array
    {
        try {
            if (! Schema::connection($connectionName)->hasTable('settings')) {
                return ['address' => '', 'hotline' => ''];
            }

            $rows = DB::connection($connectionName)
                ->table('settings')
                ->whereIn('key', ['store_address', 'store_hotline'])
                ->pluck('value', 'key');

            return [
                'address' => trim((string) ($rows->get('store_address') ?? '')),
                'hotline' => trim((string) ($rows->get('store_hotline') ?? '')),
            ];
        } catch (\Throwable) {
            return ['address' => '', 'hotline' => ''];
        }
    }

    /**
     * @param  array{key:string,name:string,prefix:string,url:string,is_current:bool,connection:string}  $branch
     */
    private function buildSingleLookupResponse(Product $product, array $branch): JsonResponse
    {
        if ($product->isReturned()) {
            return response()->json([
                'message' => 'Sản phẩm này đã được trả cho người gửi nên không thể bán.',
            ], 422);
        }

        if ($product->isConsignmentExpired()) {
            return response()->json([
                'message' => 'Sản phẩm này đã quá hạn ký gửi nên không thể bán.',
            ], 422);
        }

        $product->loadMissing([
            'category:id,public_id,name',
            'supplier:id,public_id,name',
        ]);

        return response()->json($this->formatLookupProduct($product, $branch));
    }

    /**
     * @param  array{key:string,name:string,prefix:string,url:string,is_current:bool,connection:string}  $branch
     * @return array<string, mixed>
     */
    private function formatSearchProduct(Product $product, array $branch): array
    {
        return [
            'id' => $product->id,
            'branch_key' => $branch['key'],
            'branch_name' => $branch['name'],
            'public_id' => $product->public_id,
            'public_id_display' => $product->public_id_display,
            'name' => $product->name,
            'sale_price' => (float) $product->sale_price,
            'sale_price_text' => number_format((float) $product->sale_price, 0, ',', '.').' ₫',
            'quantity' => (int) $product->quantity,
            'image_url' => $this->resolveImageUrl($product->image_path, $branch),
            'supplier' => $product->supplier ? [
                'public_id_display' => $product->supplier->public_id_display,
                'name' => $product->supplier->name,
            ] : null,
            'category' => $product->category ? [
                'public_id_display' => $product->category->public_id_display,
                'name' => $product->category->name,
            ] : null,
        ];
    }

    /**
     * @param  array{key:string,name:string,prefix:string,url:string,is_current:bool,connection:string}  $branch
     * @return array<string, mixed>
     */
    private function formatLookupProduct(Product $product, array $branch): array
    {
        return [
            'id' => $product->id,
            'branch_key' => $branch['key'],
            'branch_name' => $branch['name'],
            'public_id' => $product->public_id,
            'public_id_display' => $product->public_id_display,
            'name' => $product->name,
            'sale_price' => (float) $product->sale_price,
            'sale_price_text' => number_format((float) $product->sale_price, 0, ',', '.').' ₫',
            'quantity' => (int) $product->quantity,
            'description' => $product->description,
            'image_url' => $this->resolveImageUrl($product->image_path, $branch),
            'category' => $product->category ? [
                'public_id' => $product->category->public_id,
                'public_id_display' => $product->category->public_id_display,
                'name' => $product->category->name,
            ] : null,
            'supplier' => $product->supplier ? [
                'public_id' => $product->supplier->public_id,
                'public_id_display' => $product->supplier->public_id_display,
                'name' => $product->supplier->name,
            ] : null,
        ];
    }

    /**
     * Extract optional branch prefix such as "cs2-15" or "cs2-15-3".
     *
     * @return array{0:string|null,1:string}
     */
    private function extractBranchPrefixFromCode(string $code): array
    {
        $clean = preg_replace('/\s+/', '', trim($code)) ?? trim($code);

        if ($clean === '' || ! str_contains($clean, '-')) {
            return [null, $clean];
        }

        [$prefix, $rest] = explode('-', $clean, 2);
        $branchKey = strtolower($prefix);

        if ($rest !== '' && $this->branchManager->findBranch($branchKey) !== null) {
            return [$branchKey, $rest];
        }

        return [null, $clean];
    }

    /**
     * @return array<int, array{key:string,name:string,prefix:string,url:string,is_current:bool,connection:string}>
     */
    private function resolveTargetBranches(string $requestedBranch): array
    {
        $available = $this->branchManager->availableBranches(['products', 'sales', 'sale_items']);

        if ($requestedBranch === '' || $requestedBranch === 'all') {
            return $available;
        }

        return array_values(array_filter(
            $available,
            fn (array $branch): bool => $branch['key'] === $requestedBranch
        ));
    }

    private function findProductByCodeOnConnection(string $connectionName, string $code): ?Product
    {
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        $code = preg_replace('/\s+/', '', $code) ?? $code;

        if (str_contains($code, '-')) {
            if (! preg_match('/^\d+-\d+(?:-\d+)?$/', $code)) {
                return null;
            }

            $segments = array_values(array_filter(explode('-', $code), fn (string $segment): bool => $segment !== ''));
            $code = $segments[0] ?? $code;
        }

        $query = Product::on($connectionName)
            ->select(['id', 'public_id', 'consignment_note_id', 'category_id', 'supplier_id', 'name', 'sale_price', 'quantity', 'image_path', 'description', 'returned_at']);

        if (isset($segments)) {
            if (! $this->isExactIntegerKey($code)) {
                return null;
            }

            $product = (clone $query)->find((int) $code);

            if ($product === null || (int) ($segments[1] ?? 0) !== (int) $product->supplier_id) {
                return null;
            }

            return $product;
        }

        if ($this->isExactIntegerKey($code)) {
            $product = (clone $query)->find((int) $code);

            if ($product !== null) {
                return $product;
            }
        }

        return $query->where('public_id', $code)->first();
    }

    private function isExactIntegerKey(string $value): bool
    {
        return ctype_digit($value) && (string) (int) $value === $value;
    }

    /**
     * @return array<int, array{branch_key:string,id:int,quantity:int}>|JsonResponse
     */
    private function normalizeCheckoutItems(array $items): array|JsonResponse
    {
        $defaultBranchKey = $this->branchManager->currentBranch()['key'];
        $normalized = [];

        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $branchKey = strtolower(trim((string) ($item['branch_key'] ?? '')));

            if ($branchKey === '') {
                $branchKey = $defaultBranchKey;
            }

            if ($id <= 0 || $quantity <= 0 || preg_match('/^[a-z0-9_-]+$/', $branchKey) !== 1) {
                return response()->json([
                    'message' => 'Số lượng sản phẩm bán hàng không hợp lệ.',
                ], 422);
            }

            $compositeKey = "{$branchKey}:{$id}";
            $normalized[$compositeKey] = [
                'branch_key' => $branchKey,
                'id' => $id,
                'quantity' => ($normalized[$compositeKey]['quantity'] ?? 0) + $quantity,
            ];
        }

        $result = array_values($normalized);
        usort($result, static function (array $a, array $b): int {
            $branchCmp = strcmp($a['branch_key'], $b['branch_key']);

            return $branchCmp !== 0 ? $branchCmp : ($a['id'] <=> $b['id']);
        });

        return $result;
    }

    /**
     * @param  array<int, array{branch_key:string,id:int,quantity:int}>  $items
     * @return array<string, array<int, array{branch_key:string,id:int,quantity:int}>>
     */
    private function groupItemsByBranch(array $items): array
    {
        $grouped = [];

        foreach ($items as $item) {
            $grouped[$item['branch_key']][] = $item;
        }

        ksort($grouped);

        return $grouped;
    }

    /**
     * @param  array<int, \Illuminate\Database\ConnectionInterface>  $connections
     */
    private function rollbackConnections(array $connections): void
    {
        foreach ($connections as $conn) {
            try {
                if ($conn->transactionLevel() > 0) {
                    $conn->rollBack();
                }
            } catch (\Throwable) {
                // Ignore rollback error during failure cleanup
            }
        }
    }

    /**
     * @param  array{key:string,name:string,prefix:string,url:string,is_current:bool,connection:string}  $branch
     */
    private function resolveImageUrl(?string $imagePath, array $branch): ?string
    {
        if (! $imagePath) {
            return null;
        }

        if ($branch['is_current']) {
            if (! Storage::disk('public')->exists($imagePath)) {
                return null;
            }

            return asset('storage/'.$imagePath);
        }

        if ($branch['url'] !== '') {
            return rtrim($branch['url'], '/').'/storage/'.ltrim($imagePath, '/');
        }

        return null;
    }
}
