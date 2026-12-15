<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Group;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hoá đơn điện tử của đơn (15/12/2026): nhập / sửa / gỡ link hoá đơn, lọc + nhãn "đã xuất hoá đơn" ở danh sách, phân quyền. */
class OrderInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://hoadon.example.vn/tra-cuu?ma=ABC123&mst=0101234567';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    private function role(string $name): User
    {
        return User::factory()->create(['group_id' => Group::where('name', $name)->value('id')]);
    }

    public function test_accountant_adds_updates_and_removes_invoice(): void
    {
        $order = Order::factory()->status(Order::STATUS_PAID)->create();
        $accountant = $this->role('Kế toán');

        $this->actingAs($accountant)->get(route('backend.orders.show', $order))->assertOk()
            ->assertSee('invoice-form')->assertSee('Chưa xuất')->assertDontSee('invoice-link');

        // Không phải link http(s): từ chối
        foreach (['javascript:alert(1)', 'ftp://hoadon.vn/a.pdf', 'hoadon.vn/abc', str_repeat('a', 10)] as $bad) {
            $this->from(route('backend.orders.show', $order))->put(route('backend.orders.invoice', $order), ['_form' => 'invoice', 'invoice_url' => $bad])
                ->assertSessionHasErrors('invoice_url');
        }
        $this->assertNull($order->refresh()->invoice_url);

        $this->put(route('backend.orders.invoice', $order), ['invoice_url' => '  '.self::URL.'  '])->assertSessionHas('success');
        $order->refresh();
        $this->assertSame(self::URL, $order->invoice_url);
        $this->assertTrue($order->hasInvoice());
        $this->assertNotNull($order->invoiced_at);
        $this->assertSame($accountant->id, $order->invoiced_by);

        $this->get(route('backend.orders.show', $order))->assertSee('invoice-link')->assertSee(e(self::URL), false)
            ->assertSee('hoadon.example.vn')->assertSee('Đã xuất hoá đơn')->assertSee('Cập nhật hoá đơn');

        // Lưu lại đúng link cũ: báo không đổi
        $this->put(route('backend.orders.invoice', $order), ['invoice_url' => self::URL])->assertSessionHas('error');

        $this->put(route('backend.orders.invoice', $order), ['invoice_url' => 'https://hoadon.example.vn/moi.pdf'])->assertSessionHas('success');
        $this->assertSame('https://hoadon.example.vn/moi.pdf', $order->refresh()->invoice_url);

        // Để trống = gỡ hoá đơn
        $this->put(route('backend.orders.invoice', $order), ['invoice_url' => ''])->assertSessionHas('success');
        $order->refresh();
        $this->assertNull($order->invoice_url);
        $this->assertNull($order->invoiced_at);
        $this->assertNull($order->invoiced_by);

        $logs = AuditLog::where('auditable_type', Order::class)->where('auditable_id', $order->id)->orderBy('id')->get();
        $this->assertSame([
            'xuất hoá đơn — '.self::URL,
            'cập nhật link hoá đơn — https://hoadon.example.vn/moi.pdf',
            'gỡ hoá đơn (link cũ: https://hoadon.example.vn/moi.pdf).',
        ], $logs->map(fn ($l) => str($l->description)->after(': ')->toString())->all());
        // Hiện trong thẻ Lịch sử của đơn, kèm tên người thao tác
        $html = $this->get(route('backend.orders.show', $order))->assertSee('xuất hoá đơn — '.e(self::URL), false)
            ->assertSee('gỡ hoá đơn (link cũ: https://hoadon.example.vn/moi.pdf).')->assertSee($accountant->name)->getContent();
        // Lịch sử mới nhất lên trên: gỡ → cập nhật → xuất → … → Đặt hàng (cuối)
        preg_match_all('/<div class="[^"]*" data-event>(.*?)<\/div>/s', $html, $m);
        $events = array_map(fn ($e) => trim(preg_replace('/\s+/', ' ', strip_tags($e))), $m[1]);
        $this->assertStringContainsString('gỡ hoá đơn', $events[0]);
        $this->assertStringContainsString('cập nhật link hoá đơn', $events[1]);
        $this->assertStringContainsString('xuất hoá đơn', $events[2]);
        $this->assertStringEndsWith('Đặt hàng', end($events));
        $this->assertSame(self::URL, $logs[0]->changes['new']['invoice_url']);
        $this->assertNull($logs[0]->changes['old']['invoice_url']);
    }

    public function test_unpaid_order_cannot_be_invoiced(): void
    {
        $pending = Order::factory()->create();
        $cancelled = Order::factory()->status(Order::STATUS_CANCELLED)->create();
        $this->actingAs($this->role('Kế toán'));

        foreach ([$pending, $cancelled] as $order) {
            $this->get(route('backend.orders.show', $order))->assertOk()->assertDontSee('data-card="invoice"', false);
            $this->put(route('backend.orders.invoice', $order), ['invoice_url' => self::URL])->assertSessionHas('error');
            $this->assertNull($order->refresh()->invoice_url);
        }
    }

    public function test_list_filter_and_label(): void
    {
        $invoiced = Order::factory()->status(Order::STATUS_COMPLETED)->create();
        $invoiced->forceFill(['invoice_url' => self::URL, 'invoiced_at' => now()])->save();
        $paid = Order::factory()->status(Order::STATUS_PAID)->create();
        $pending = Order::factory()->create();
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->get('/backend/order')->assertOk()->assertSee($invoiced->code)->assertSee($paid->code)->assertSee($pending->code)
            ->assertSee('Đã xuất HĐ')->assertSee('data-filter="invoice"', false);
        // Mỗi đơn một ô hoá đơn: đã xuất / chưa xuất (đơn đã thanh toán) / — (chưa thanh toán)
        $html = $this->get('/backend/order')->getContent();
        $this->assertSame(3, substr_count($html, 'data-invoice-cell'));
        $this->assertSame(1, substr_count($html, 'data-invoiced '));
        $this->assertSame(1, substr_count($html, 'data-not-invoiced'));
        $this->get('/backend/order?invoice=yes')->assertSee($invoiced->code)->assertDontSee($paid->code)->assertDontSee($pending->code)
            ->assertSee('Hoá đơn: Đã xuất hoá đơn');
        // "Chưa xuất": chỉ đơn đã thanh toán chưa có hoá đơn
        $this->get('/backend/order?invoice=no')->assertSee($paid->code)->assertDontSee($invoiced->code)->assertDontSee($pending->code)
            ->assertDontSee('data-invoiced ', false)->assertSee('Chưa xuất HĐ');
        $this->get('/backend/order?invoice=abc')->assertOk()->assertSee($pending->code);
        // Kết hợp với tab trạng thái
        $this->get('/backend/order?invoice=yes&tab=paid')->assertDontSee($invoiced->code);
    }

    public function test_requires_invoice_permission(): void
    {
        $order = Order::factory()->status(Order::STATUS_PAID)->create();
        $order->forceFill(['invoice_url' => self::URL, 'invoiced_at' => now()])->save();

        // Vận hành / CSKH: xem được link hoá đơn, không sửa được
        foreach (['Vận hành', 'CSKH'] as $role) {
            $this->actingAs($this->role($role))->get(route('backend.orders.show', $order))->assertOk()
                ->assertSee('invoice-link')->assertDontSee('invoice-form');
            $this->put(route('backend.orders.invoice', $order), ['invoice_url' => ''])->assertForbidden();
        }
        $this->assertSame(self::URL, $order->refresh()->invoice_url);

        $this->assertContains('order/invoice', Group::where('name', 'Kế toán')->first()->permission_data);
        $custom = User::factory()->create(['group_id' => Group::factory()->withPermissions('backend_access', 'order', 'order/invoice')->create()->id]);
        $this->actingAs($custom)->put(route('backend.orders.invoice', $order), ['invoice_url' => ''])->assertSessionHas('success');
    }

    public function test_payment_card_shows_buyer_email(): void
    {
        $order = Order::factory()->status(Order::STATUS_PAID)->create();
        $order->member->forceFill(['email' => 'nguoimua@example.vn'])->saveQuietly();
        $pending = Order::factory()->create();
        $pending->member->forceFill(['email' => 'chuatra@example.vn'])->saveQuietly();
        $this->actingAs($this->role('Kế toán'));

        $this->get(route('backend.orders.show', $order))->assertSee('Email người đặt')->assertSee('mailto:nguoimua@example.vn', false);
        $order->member->forceFill(['email' => null])->saveQuietly();
        $this->get(route('backend.orders.show', $order))->assertSee('Chưa có email');
        // Đơn chưa thanh toán không có thẻ Thanh toán
        $this->get(route('backend.orders.show', $pending))->assertDontSee('Email người đặt');
    }
}
