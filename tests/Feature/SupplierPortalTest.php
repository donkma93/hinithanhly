<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ConsignmentNote;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SupplierPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_supplier_portal_only_shows_current_month_unpaid_amount_and_hides_paid_previous_month(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 20, 10, 0, 0, 'Asia/Ho_Chi_Minh'));

        $user = User::create([
            'name' => 'Nhân viên tra cứu',
            'email' => 'portal@example.com',
            'password' => 'password',
        ]);

        $category = Category::create([
            'name' => 'Áo nữ',
            'description' => null,
            'is_active' => true,
        ]);

        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'ncc_it_san_pham',
            'name' => 'Nhà cung cấp Portal',
            'phone' => '0901 234 567',
            'bank_name' => 'VCB',
            'bank_account_name' => 'Nhà cung cấp Portal',
            'bank_account_number' => '123456789',
            'notes' => null,
        ]);

        Setting::set('supplier_discount_ncc_it_san_pham', 0);

        // Round 1 (May - previous month): completely sold out & already paid in May -> should NOT appear!
        $mayConsignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => Carbon::create(2026, 5, 1)->toDateString(),
            'quantity' => 1,
            'notes' => null,
        ]);

        $mayProduct = Product::create([
            'consignment_note_id' => $mayConsignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Váy tháng trước đã trả tiền',
            'sale_price' => 999000,
            'quantity' => 0,
            'image_path' => null,
            'description' => null,
        ]);

        $maySale = Sale::create([
            'user_id' => $user->id,
            'payment_method' => 'cash',
            'total_amount' => 999000,
            'items_count' => 1,
            'completed_at' => Carbon::create(2026, 5, 15, 14, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        SaleItem::create([
            'sale_id' => $maySale->id,
            'product_id' => $mayProduct->id,
            'product_public_id' => (string) $mayProduct->public_id,
            'product_name' => $mayProduct->name,
            'quantity' => 1,
            'unit_price' => 999000,
            'line_total' => 999000,
        ]);

        SupplierPayment::create([
            'supplier_id' => $supplier->id,
            'user_id' => $user->id,
            'payment_reference' => 'PAY-MAY-2026',
            'period_from' => '2026-05-01',
            'period_to' => '2026-05-31',
            'gross_amount' => 999000,
            'discount_rate' => 0,
            'discount_amount' => 0,
            'payable_amount' => 999000,
            'bank_name' => 'VCB',
            'bank_account_name' => 'Nhà cung cấp Portal',
            'bank_account_number' => '123456789',
            'qr_url' => 'https://example.com/qr',
            'payload' => 'May paid',
            'paid_at' => Carbon::create(2026, 5, 31, 18, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        // Round 2 (June - current month): active stock + unpaid current-month sales
        $juneConsignment1 = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => Carbon::create(2026, 6, 5)->toDateString(),
            'quantity' => 5,
            'notes' => null,
        ]);

        $juneConsignment2 = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => Carbon::create(2026, 6, 12)->toDateString(),
            'quantity' => 3,
            'notes' => null,
        ]);

        $shirt = Product::create([
            'consignment_note_id' => $juneConsignment1->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Áo còn tồn',
            'sale_price' => 180000,
            'quantity' => 3,
            'image_path' => null,
            'description' => null,
        ]);

        $pants = Product::create([
            'consignment_note_id' => $juneConsignment2->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Quần còn tồn',
            'sale_price' => 250000,
            'quantity' => 2,
            'image_path' => null,
            'description' => null,
        ]);

        $juneSale = Sale::create([
            'user_id' => $user->id,
            'payment_method' => 'cash',
            'total_amount' => 610000,
            'items_count' => 2,
            'completed_at' => Carbon::create(2026, 6, 18, 10, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        SaleItem::create([
            'sale_id' => $juneSale->id,
            'product_id' => $shirt->id,
            'product_public_id' => (string) $shirt->public_id,
            'product_name' => $shirt->name,
            'quantity' => 2,
            'unit_price' => 180000,
            'line_total' => 360000,
        ]);

        SaleItem::create([
            'sale_id' => $juneSale->id,
            'product_id' => $pants->id,
            'product_public_id' => (string) $pants->public_id,
            'product_name' => $pants->name,
            'quantity' => 1,
            'unit_price' => 250000,
            'line_total' => 250000,
        ]);

        // 1. Before June is paid: shows June unpaid 610.000 ₫, hides May paid round & 999.000 ₫
        $response = $this->get(route('home', ['phone' => '0901234567']));

        $response->assertOk();
        $response->assertViewIs('welcome');
        $response->assertSee('Nhà cung cấp Portal');
        $response->assertSee('Tháng 06/2026');
        $response->assertSee('Chưa thanh toán');
        $response->assertSee('Lần ký gửi 2');
        $response->assertSee('05/06/2026 - 12/06/2026');
        $response->assertSee('610.000 ₫');
        $response->assertSee('15 ngày');
        $response->assertSee('20/07/2026');
        $response->assertSee('Còn 30 ngày');
        // Previous month (paid + 0 stock) must NOT be shown
        $response->assertDontSee('Lần ký gửi 1');
        $response->assertDontSee('01/05/2026');
        $response->assertDontSee('999.000 ₫');
        // Product names must NOT be leaked
        $response->assertDontSee('Áo còn tồn');
        $response->assertDontSee('Quần còn tồn');
        $response->assertDontSee('Váy tháng trước đã trả tiền');

        // 2. Once June is paid -> unpaid drops to 0 ₫ (610.000 ₫ no longer displayed)
        SupplierPayment::create([
            'supplier_id' => $supplier->id,
            'user_id' => $user->id,
            'payment_reference' => 'PAY-JUN-2026',
            'period_from' => '2026-06-01',
            'period_to' => '2026-06-30',
            'gross_amount' => 610000,
            'discount_rate' => 0,
            'discount_amount' => 0,
            'payable_amount' => 610000,
            'bank_name' => 'VCB',
            'bank_account_name' => 'Nhà cung cấp Portal',
            'bank_account_number' => '123456789',
            'qr_url' => 'https://example.com/qr-jun',
            'payload' => 'June paid',
            'paid_at' => Carbon::create(2026, 6, 19, 15, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        $afterPaidResponse = $this->get(route('home', ['phone' => '0901234567']));
        $afterPaidResponse->assertOk();
        $afterPaidResponse->assertDontSee('610.000 ₫');
        $afterPaidResponse->assertSee('0 ₫');
        // Active stock round still shows remaining stock & expiry
        $afterPaidResponse->assertSee('Lần ký gửi 2');
    }

    public function test_supplier_portal_shows_helpful_message_when_phone_is_missing(): void
    {
        $response = $this->get('/?phone=0999999999');

        $response->assertOk();
        $response->assertViewIs('welcome');
        $response->assertSee('Không tìm thấy nhà cung cấp phù hợp');
        $response->assertSee('số điện thoại đã đăng ký');
    }

    public function test_supplier_portal_finds_unpaid_sales_across_duplicate_phone_suppliers_and_deleted_consignments(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 0, 0, 'Asia/Ho_Chi_Minh'));

        $user = User::create([
            'name' => 'Nhân viên',
            'email' => 'dup-phone@example.com',
            'password' => 'password',
        ]);

        $category = Category::create(['name' => 'Váy', 'is_active' => true]);
        Setting::set('supplier_discount_ncc_it_san_pham', 30);

        // Older supplier record with the same phone (0 stock, 0 sales in Dec 2026)
        Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'ncc_it_san_pham',
            'name' => 'Nguyễn Thị Thu Uyên (Cũ)',
            'phone' => "+84 356 954 271\u{00A0}",
        ]);

        // Newer supplier record (#1406 style) with unpaid sale of 90,000 -> after 30% discount = 63,000 đ
        $newerSupplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'ncc_it_san_pham',
            'name' => 'Nguyễn Thị Thu Uyên',
            'phone' => '0356954271',
        ]);

        $consignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $newerSupplier->id,
            'sent_date' => '2026-11-28',
            'quantity' => 1,
        ]);

        $product = Product::create([
            'consignment_note_id' => $consignment->id,
            'supplier_id' => $newerSupplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Sản phẩm đã bán',
            'sale_price' => 90000,
            'quantity' => 0,
        ]);

        // Even if the consignment note was soft-deleted after selling, the unpaid sale MUST still be found!
        $consignment->delete();

        $sale = Sale::create([
            'user_id' => $user->id,
            'payment_method' => 'transfer',
            'total_amount' => 90000,
            'items_count' => 1,
            'completed_at' => Carbon::create(2026, 12, 3, 15, 0, 0, 'Asia/Ho_Chi_Minh'),
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_public_id' => (string) $product->public_id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 90000,
            'line_total' => 90000,
        ]);

        $response = $this->get(route('home', ['phone' => '0356954271']));

        $response->assertOk();
        $response->assertSee('Nguyễn Thị Thu Uyên');
        $response->assertSee('63.000 ₫');
        $response->assertDontSee('Sản phẩm đã bán');
    }

    public function test_supplier_portal_hides_expired_consignment_rounds_even_when_unsold_stock_remains(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 21, 0, 0, 'Asia/Ho_Chi_Minh'));

        $user = User::create([
            'name' => 'Nhân viên',
            'email' => 'expired-portal@example.com',
            'password' => 'password',
        ]);

        $category = Category::create(['name' => 'Áo', 'is_active' => true]);

        $supplier = Supplier::create([
            'responsible_user_id' => $user->id,
            'type' => 'ncc_it_san_pham',
            'name' => 'NCC Có Đợt Hết Hạn',
            'phone' => '0933444555',
        ]);

        // Round 1: sent 60 days ago (EXPIRED) with 3 unsold items remaining -> MUST be hidden!
        $expiredConsignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => Carbon::now()->subDays(60)->toDateString(),
            'quantity' => 3,
        ]);

        Product::create([
            'consignment_note_id' => $expiredConsignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Áo quá hạn chưa trả',
            'sale_price' => 150000,
            'quantity' => 3,
        ]);

        // Round 2: sent 10 days ago (ACTIVE, 35 days remaining) with 2 items -> MUST be shown!
        $activeConsignment = ConsignmentNote::create([
            'responsible_user_id' => $user->id,
            'supplier_id' => $supplier->id,
            'sent_date' => Carbon::now()->subDays(10)->toDateString(),
            'quantity' => 2,
        ]);

        Product::create([
            'consignment_note_id' => $activeConsignment->id,
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'created_by_id' => $user->id,
            'name' => 'Áo còn hạn',
            'sale_price' => 200000,
            'quantity' => 2,
        ]);

        $response = $this->get(route('home', ['phone' => '0933444555']));

        $response->assertOk();
        $response->assertSee('NCC Có Đợt Hết Hạn');
        $response->assertSee('Lần ký gửi 2');
        $response->assertSee('Còn 35 ngày');
        // Expired Round 1 must NOT appear on public lookup page
        $response->assertDontSee('Lần ký gửi 1');
        $response->assertDontSee('Quá hạn');
    }
}
