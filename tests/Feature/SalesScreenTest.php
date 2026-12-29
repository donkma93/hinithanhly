<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ConsignmentNote;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesScreenTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_users_see_the_supplier_portal_on_the_home_page(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertViewIs('welcome');
        $response->assertSee('Tra cứu tồn kho ký gửi');
        $response->assertSee('Số điện thoại');
        $response->assertSee('Home');
        $response->assertSee('Tra cứu');
        $response->assertSee('Địa chỉ');
    }

    public function test_sales_lookup_returns_product_payload_for_scanned_code(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales@example.com',
            'password' => 'password',
        ]);
        $category = Category::create([
            'name' => 'Quần áo',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp A',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Áo thun QR',
            'sale_price' => 125000,
            'quantity' => 3,
            'image_path' => null,
            'description' => 'Sản phẩm test',
        ]);

        $response = $this->getJson('/ban-hang/products/'.$product->public_id);

        $response->assertOk();
        $response->assertJsonPath('id', $product->id);
        $response->assertJsonPath('public_id', $product->public_id);
        $response->assertJsonPath('name', 'Áo thun QR');
        $response->assertJsonPath('sale_price', 125000);
    }

    public function test_sales_lookup_accepts_the_printed_label_code_format(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales-label@example.com',
            'password' => 'password',
        ]);
        $category = Category::create([
            'name' => 'Phụ kiện',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp B',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Túi đeo chéo',
            'sale_price' => 99000,
            'quantity' => 2,
            'image_path' => null,
            'description' => null,
        ]);

        $labelCode = $product->id.'-'.$product->supplier_id;

        $response = $this->getJson('/ban-hang/products/'.$labelCode);

        $response->assertOk();
        $response->assertJsonPath('id', $product->id);
        $response->assertJsonPath('public_id', $product->public_id);
        $response->assertJsonPath('name', 'Túi đeo chéo');
    }

    public function test_sales_lookup_rejects_non_exact_codes(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales-non-exact@example.com',
            'password' => 'password',
        ]);
        $category = Category::create([
            'name' => 'Đồng hồ',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp mã chuẩn',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Đồng hồ mã chuẩn',
            'sale_price' => 199000,
            'quantity' => 1,
            'image_path' => null,
            'description' => null,
        ]);

        $this->getJson('/ban-hang/products/0'.$product->public_id)
            ->assertNotFound();

        $this->getJson('/ban-hang/products/'.$product->public_id.'-sai')
            ->assertNotFound();

        $this->getJson('/ban-hang/products/'.$product->id.'-'.($supplier->id + 1).'-1')
            ->assertNotFound();
    }

    public function test_sales_search_only_returns_exact_product_codes(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales-exact-search@example.com',
            'password' => 'password',
        ]);
        $category = Category::create([
            'name' => 'Mũ nón',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp exact',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Mũ bucket exact',
            'sale_price' => 79000,
            'quantity' => 1,
            'image_path' => null,
            'description' => null,
        ]);

        $this->getJson(route('sales.search', ['query' => $product->public_id]))
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $product->id);

        $this->getJson(route('sales.search', ['query' => 'Mũ bucket exact']))
            ->assertOk()
            ->assertJsonCount(0, 'items');

        $this->getJson(route('sales.search', ['query' => '0'.$product->public_id]))
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }

    public function test_sales_checkout_allows_multiple_units_when_stock_is_available(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales-checkout@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create([
            'name' => 'Phụ kiện',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp C',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Ví test',
            'sale_price' => 88000,
            'quantity' => 3,
            'image_path' => null,
            'description' => null,
        ]);

        $response = $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
            'payment_method' => 'cash',
        ]);

        $response->assertOk();

        $product->refresh();
        $this->assertSame(1, $product->quantity);

        $saleItem = SaleItem::query()->latest('id')->first();
        $this->assertNotNull($saleItem);
        $this->assertSame(2, $saleItem->quantity);
        $this->assertSame(176000.0, (float) $saleItem->line_total);
    }

    public function test_sales_checkout_combines_duplicate_product_lines_and_rejects_quantity_over_stock(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales-checkout-duplicates@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create([
            'name' => 'Phụ kiện',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp C',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Ví test',
            'sale_price' => 88000,
            'quantity' => 3,
            'image_path' => null,
            'description' => null,
        ]);

        $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 1],
                ['id' => $product->id, 'quantity' => 1],
            ],
            'payment_method' => 'cash',
        ])->assertOk();

        $product->refresh();
        $this->assertSame(1, $product->quantity);

        $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
            'payment_method' => 'cash',
        ])->assertStatus(422)
            ->assertJsonPath('message', "Sản phẩm {$product->name} không đủ tồn kho.");
    }

    public function test_sales_checkout_allows_transfer_without_generating_qr_first(): void
    {
        $user = User::create([
            'name' => 'Nhân viên bán hàng',
            'email' => 'sales-transfer@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create([
            'name' => 'Giày dép',
            'description' => null,
            'is_active' => true,
        ]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'Nhà cung cấp D',
            'phone' => null,
            'bank_name' => null,
            'bank_account_name' => null,
            'bank_account_number' => null,
            'notes' => null,
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Giày test',
            'sale_price' => 150000,
            'quantity' => 1,
            'image_path' => null,
            'description' => null,
        ]);

        $response = $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 1],
            ],
            'payment_method' => 'transfer',
        ]);

        $response->assertOk()
            ->assertJsonPath('payment_method', 'transfer');

        $sale = Sale::query()->latest('id')->first();

        $this->assertNotNull($sale);
        $this->assertSame('transfer', $sale->payment_method);
        $this->assertNull($sale->payment_reference);
    }

    public function test_sales_checkout_records_and_displays_real_vietnam_time_and_suppliers_sort_newest_first(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 11, 24, 21, 30, 0, 'Asia/Ho_Chi_Minh'));

        try {
            $user = User::create([
                'name' => 'Thu ngân Realtime',
                'email' => 'realtime@example.com',
                'password' => 'password',
            ]);
            $role = \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
            foreach (['sales.records.view', 'products.view', 'consignments.view'] as $perm) {
                $role->givePermissionTo(\App\Models\Permission::findOrCreate($perm, 'web'));
            }
            $user->assignRole($role);
            $this->actingAs($user);

            $category = Category::create(['name' => 'Áo khoác', 'is_active' => true]);

            $olderSupplier = Supplier::create([
                'responsible_user_id' => $user->id,
                'type' => 'ncc_it_san_pham',
                'name' => 'An Nhà Cung Cấp Cũ',
                'phone' => '0900000001',
            ]);
            $olderSupplier->forceFill(['created_at' => now()->subDays(2)])->save();

            $newerSupplier = Supplier::create([
                'responsible_user_id' => $user->id,
                'type' => 'ncc_it_san_pham',
                'name' => 'Zeta Nhà Cung Cấp Mới',
                'phone' => '0900000002',
            ]);
            $newerSupplier->forceFill(['created_at' => now()])->save();

            $consignment = ConsignmentNote::create([
                'responsible_user_id' => $user->id,
                'supplier_id' => $newerSupplier->id,
                'sent_date' => now()->toDateString(),
                'quantity' => 2,
            ]);

            $product = Product::create([
                'consignment_note_id' => $consignment->id,
                'supplier_id' => $newerSupplier->id,
                'category_id' => $category->id,
                'created_by_id' => $user->id,
                'name' => 'Áo Realtime',
                'sale_price' => 199000,
                'quantity' => 2,
            ]);

            // 1. Checkout records exact real Vietnam time (21:30) and sold-products displays 24/11/2026 21:30
            $this->postJson(route('sales.checkout'), [
                'items' => [['id' => $product->id, 'quantity' => 1]],
                'payment_method' => 'cash',
            ])->assertOk();

            $sale = Sale::query()->latest('id')->firstOrFail();
            $this->assertSame('2026-11-24 21:30:00', $sale->completed_at->format('Y-m-d H:i:s'));

            $this->get(route('sold-products.index'))
                ->assertOk()
                ->assertSee('24/11/2026 21:30');

            // 2. Supplier search lists newest supplier (Zeta) BEFORE older supplier (An)
            $productsPage = $this->get(route('products.index'))->assertOk();
            $productsPage->assertViewHas('suppliers', function ($suppliers) use ($newerSupplier, $olderSupplier): bool {
                $ids = $suppliers->pluck('id')->all();

                return array_search($newerSupplier->id, $ids, true) < array_search($olderSupplier->id, $ids, true);
            });

            $consignmentsPage = $this->get(route('consignments.index'))->assertOk();
            $consignmentsPage->assertViewHas('suppliers', function ($suppliers) use ($newerSupplier, $olderSupplier): bool {
                $ids = $suppliers->pluck('id')->all();

                return array_search($newerSupplier->id, $ids, true) < array_search($olderSupplier->id, $ids, true);
            });
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_sales_checkout_handles_multiple_distinct_products_null_public_id_and_expired_or_retried_payment_token(): void
    {
        $user = User::create([
            'name' => 'Thu ngân nhiều SP',
            'email' => 'multi-item-checkout@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create(['name' => 'Thời trang', 'is_active' => true]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'NCC nhiều SP',
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 15,
        ]);

        $p1 = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Sản phẩm 1',
            'sale_price' => 100000,
            'quantity' => 5,
        ]);
        $p2 = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Sản phẩm 2 (null public_id)',
            'sale_price' => 200000,
            'quantity' => 5,
        ]);
        $p3 = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Sản phẩm 3',
            'sale_price' => 50000,
            'quantity' => 5,
        ]);

        // Simulate a legacy product whose public_id column is NULL
        \Illuminate\Support\Facades\DB::table('products')->where('id', $p2->id)->update(['public_id' => null]);

        Setting::set('bank_name', 'vietcombank');
        Setting::set('bank_account', '0123456789');
        Setting::set('bank_account_name', 'COHANKYGUI');

        $items = [
            ['id' => $p3->id, 'quantity' => 2],
            ['id' => $p1->id, 'quantity' => 1],
            ['id' => $p2->id, 'quantity' => 1],
        ];

        $paymentResp = $this->postJson(route('sales.createPayment'), ['items' => $items])->assertOk();
        $token = (string) $paymentResp->json('payment_token');

        // 1. Even if cache evicted/expired the token, transfer checkout of 3 items (including null public_id) MUST succeed!
        \Illuminate\Support\Facades\Cache::forget("sales.payment.{$token}");

        $checkoutResp = $this->postJson(route('sales.checkout'), [
            'items' => $items,
            'payment_method' => 'transfer',
            'payment_token' => $token,
        ])->assertOk();

        $sale = Sale::query()->findOrFail($checkoutResp->json('sale_id'));
        $this->assertSame(400000.0, (float) $sale->total_amount);
        $this->assertSame(3, $sale->items_count);
        $this->assertSame(3, $sale->items()->count());
        $this->assertSame((string) $p2->id, $sale->items()->where('product_id', $p2->id)->value('product_public_id'));
        $this->assertSame(4, $p1->fresh()->quantity);
        $this->assertSame(4, $p2->fresh()->quantity);
        $this->assertSame(3, $p3->fresh()->quantity);

        // 2. If a payment token is valid, a second failed attempt (over-stock) does NOT prevent checking out once corrected
        $validPayment = $this->postJson(route('sales.createPayment'), [
            'items' => [
                ['id' => $p1->id, 'quantity' => 1],
                ['id' => $p3->id, 'quantity' => 1],
            ],
        ])->assertOk();
        $validToken = (string) $validPayment->json('payment_token');

        $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $p1->id, 'quantity' => 99],
                ['id' => $p3->id, 'quantity' => 1],
            ],
            'payment_method' => 'transfer',
            'payment_token' => $validToken,
        ])->assertStatus(422);

        $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $p1->id, 'quantity' => 1],
                ['id' => $p3->id, 'quantity' => 1],
            ],
            'payment_method' => 'transfer',
            'payment_token' => $validToken,
        ])->assertOk();

        $this->assertSame(3, $p1->fresh()->quantity);
        $this->assertSame(2, $p3->fresh()->quantity);
    }

    public function test_sales_print_invoice_renders_items_total_and_exact_vietqr_without_deducting_stock_and_reuses_reference_on_checkout(): void
    {
        $user = User::create([
            'name' => 'Thu ngân In Bill',
            'email' => 'print-invoice@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create(['name' => 'Váy đầm', 'is_active' => true]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'NCC In Hóa Đơn',
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 5,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Đầm hoa nhí',
            'sale_price' => 175000,
            'quantity' => 5,
        ]);

        Setting::set('bank_name', 'vietcombank');
        Setting::set('bank_account', '0123456789');
        Setting::set('bank_account_name', 'NGUYEN VAN A');
        Setting::set('store_address', '99 Trần Hưng Đạo, Hà Nội');
        Setting::set('store_hotline', '0912 000 999');

        // Sales screen shows the print invoice button
        $this->get(route('sales.index'))
            ->assertOk()
            ->assertSee('In hóa đơn (kèm QR)');

        // Print invoice for 2 units (= 350,000 đ) before checkout
        $printResponse = $this->postJson(route('sales.printInvoice'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
        ]);

        $printResponse->assertOk()
            ->assertJsonPath('total', 350000)
            ->assertJsonPath('total_quantity', 2)
            ->assertJsonCount(1, 'payments');

        $html = (string) $printResponse->json('html');
        $token = (string) $printResponse->json('payment_token');
        $reference = (string) $printResponse->json('payments.0.payment_reference');
        $content = (string) $printResponse->json('payments.0.payment_content');

        $this->assertNotEmpty($token);
        $this->assertNotEmpty($reference);
        $this->assertStringContainsString('Đầm hoa nhí', $html);
        $this->assertStringContainsString('350.000', $html);
        $this->assertStringContainsString('vietcombank-0123456789-compact2.png?amount=350000', $html);
        $this->assertStringContainsString('NGUYEN VAN A', $html);
        $this->assertStringContainsString($content, $html);
        $this->assertStringContainsString('99 Trần Hưng Đạo, Hà Nội', $html);
        $this->assertStringContainsString('Thu ngân In Bill', $html);

        // Stock must NOT be deducted yet by printing the invoice
        $this->assertSame(5, $product->fresh()->quantity);

        // Re-printing with the same payment_token reuses the exact same reference & transfer content
        $reprintResponse = $this->postJson(route('sales.printInvoice'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
            'payment_token' => $token,
        ]);

        $reprintResponse->assertOk()
            ->assertJsonPath('payment_token', $token)
            ->assertJsonPath('payments.0.payment_reference', $reference)
            ->assertJsonPath('payments.0.payment_content', $content);

        // Completing checkout with the printed payment_token saves the exact printed reference & deducts stock
        $this->postJson(route('sales.checkout'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
            'payment_method' => 'transfer',
            'payment_token' => $token,
        ])->assertOk();

        $this->assertSame(3, $product->fresh()->quantity);
        $sale = Sale::query()->latest('id')->firstOrFail();
        $this->assertSame($reference, $sale->payment_reference);
        $this->assertSame(350000.0, (float) $sale->total_amount);
    }

    public function test_sales_print_invoice_returns_422_when_bank_is_not_configured_or_stock_is_insufficient(): void
    {
        $user = User::create([
            'name' => 'Thu ngân Check Lỗi',
            'email' => 'print-error@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create(['name' => 'Áo sơ mi', 'is_active' => true]);
        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'NCC Check Lỗi',
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => now()->toDateString(),
            'quantity' => 1,
        ]);
        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Áo sơ mi trắng',
            'sale_price' => 120000,
            'quantity' => 1,
        ]);

        // Missing bank config -> 422
        $this->postJson(route('sales.printInvoice'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 1],
            ],
        ])->assertStatus(422)
            ->assertJsonPath('missing_bank_branch', 'cs1');

        // Configure bank, then test quantity exceeding stock -> 422
        Setting::set('bank_name', 'mb');
        Setting::set('bank_account', '9999888877');
        Setting::set('bank_account_name', 'CHU SHOP');

        $this->postJson(route('sales.printInvoice'), [
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Sản phẩm Áo sơ mi trắng không đủ tồn kho.');
    }

    public function test_sales_checkout_completes_large_multi_item_orders_for_both_cash_and_transfer(): void
    {
        $user = User::create([
            'name' => 'Thu ngân đơn lớn',
            'email' => 'large-order@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

        $category = Category::create(['name' => 'Đơn lớn', 'is_active' => true]);
        $consignmentSupplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'ncc_it_san_pham',
            'name' => 'NCC ký gửi đơn lớn',
        ]);
        $giftSupplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'cho_tang',
            'name' => 'NCC cho tặng đơn lớn',
        ]);
        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $consignmentSupplier->id,
            'sent_date' => now()->subDays(5)->toDateString(),
            'quantity' => 200,
        ]);

        Setting::set('bank_name', 'vietcombank');
        Setting::set('bank_account', '0123456789');
        Setting::set('bank_account_name', 'COHANKYGUI');

        $products = [];
        for ($i = 1; $i <= 30; $i++) {
            $useGift = $i % 3 === 0;
            $products[] = Product::create([
                'consignment_note_id' => $consignment->id,
                'supplier_id' => $useGift ? $giftSupplier->id : $consignmentSupplier->id,
                'category_id' => $category->id,
                'created_by_id' => $user->id,
                'name' => "Sản phẩm lớn #{$i}",
                'sale_price' => 50000 + ($i * 1000),
                'quantity' => 10,
            ]);
        }

        // 1. Large TRANSFER order: 30 distinct items, varying quantities (total 60 units)
        $transferItems = [];
        $expectedTransferTotal = 0.0;
        foreach ($products as $idx => $product) {
            $qty = ($idx % 3) + 1; // 1, 2, or 3 units each
            $transferItems[] = ['id' => $product->id, 'quantity' => $qty];
            $expectedTransferTotal += (float) $product->sale_price * $qty;
        }

        $paymentResp = $this->postJson(route('sales.createPayment'), ['items' => $transferItems])
            ->assertOk()
            ->assertJsonPath('total', (int) $expectedTransferTotal);
        $token = (string) $paymentResp->json('payment_token');

        $this->postJson(route('sales.printInvoice'), [
            'items' => $transferItems,
            'payment_token' => $token,
        ])->assertOk()
            ->assertJsonPath('total', (int) $expectedTransferTotal);

        $transferCheckout = $this->postJson(route('sales.checkout'), [
            'items' => $transferItems,
            'payment_method' => 'transfer',
            'payment_token' => $token,
        ])->assertOk();

        $transferSale = Sale::query()->findOrFail($transferCheckout->json('sale_id'));
        $this->assertSame('transfer', $transferSale->payment_method);
        $this->assertSame($expectedTransferTotal, (float) $transferSale->total_amount);
        $this->assertSame(30, $transferSale->items()->count());

        // 2. Large CASH order: 30 distinct items, 2 units each (total 60 units)
        $cashItems = [];
        $expectedCashTotal = 0.0;
        foreach ($products as $product) {
            $cashItems[] = ['id' => $product->id, 'quantity' => 2];
            $expectedCashTotal += (float) $product->sale_price * 2;
        }

        $cashCheckout = $this->postJson(route('sales.checkout'), [
            'items' => $cashItems,
            'payment_method' => 'cash',
        ])->assertOk();

        $cashSale = Sale::query()->findOrFail($cashCheckout->json('sale_id'));
        $this->assertSame('cash', $cashSale->payment_method);
        $this->assertSame($expectedCashTotal, (float) $cashSale->total_amount);
        $this->assertSame(30, $cashSale->items()->count());

        // Verify exact stock remaining for every single product
        foreach ($products as $idx => $product) {
            $transferQty = ($idx % 3) + 1;
            $expectedRemaining = 10 - $transferQty - 2;
            $this->assertSame($expectedRemaining, $product->fresh()->quantity);
        }
    }

    public function test_pos_scan_routes_are_stateless_and_file_session_driver_uses_safe_locking_handler(): void
    {
        $sessionManager = app('session');
        $fileDriver = $sessionManager->driver('file');
        $this->assertInstanceOf(\App\Support\SafeFileSessionHandler::class, $fileDriver->getHandler());

        // Verify SafeFileSessionHandler read/write round-trip preserves full payload
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hini_safe_sess_'.uniqid();
        @mkdir($tempDir, 0755, true);
        try {
            $handler = new \App\Support\SafeFileSessionHandler(app('files'), $tempDir, 120);
            $sessionId = 'test_session_123456';
            $payloadA = serialize(['_token' => 'abc', 'login_web_test' => 1]);
            $payloadB = serialize(['_token' => 'xyz', 'login_web_test' => 1, 'items' => range(1, 50)]);

            $this->assertTrue($handler->write($sessionId, $payloadA));
            $this->assertSame($payloadA, $handler->read($sessionId));

            $this->assertTrue($handler->write($sessionId, $payloadB));
            $this->assertSame($payloadB, $handler->read($sessionId));
        } finally {
            app('files')->deleteDirectory($tempDir);
        }

        // Verify read-only POS scan/search endpoints skip StartSession middleware so rapid scanning never touches session files
        $routes = app('router')->getRoutes();
        foreach (['sales.search', 'sales.lookup'] as $routeName) {
            $route = $routes->getByName($routeName);
            $this->assertNotNull($route, "Route [{$routeName}] should exist.");
            $excluded = $route->excludedMiddleware();
            $this->assertContains(\Illuminate\Session\Middleware\StartSession::class, $excluded);
        }
    }
}
