<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V2\Admin\TrafficResetController;
use App\Jobs\NodeUserSyncJob;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\GiftCardService;
use App\Services\OrderService;
use App\Services\TrafficResetService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrafficResetPlanQuotaTest extends TestCase
{
    use RefreshDatabase;

    private const GIB = 1073741824;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([NodeUserSyncJob::class]);
        Redis::shouldReceive('publish')->byDefault()->andReturn(1);
        Route::post('/_tests/admin/traffic-reset/reset-user', [TrafficResetController::class, 'resetUser']);
        Carbon::setTestNow('2026-12-04 16:30:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createPlan(int $gb = 300, array $overrides = []): Plan
    {
        return Plan::create(array_replace([
            'name' => '标准套餐',
            'group_id' => 1,
            'transfer_enable' => $gb,
            'show' => true,
            'sell' => true,
            'renew' => true,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'prices' => [
                Plan::PERIOD_MONTHLY => 2000,
                Plan::PERIOD_RESET_TRAFFIC => 500,
            ],
        ], $overrides));
    }

    private function createUser(Plan $plan, array $overrides = []): User
    {
        return User::create(array_replace([
            'email' => Str::random(10) . '@quota.example.invalid',
            'password' => password_hash('unused-password', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'plan_id' => $plan->id,
            'group_id' => $plan->group_id,
            'transfer_enable' => $plan->transfer_enable * self::GIB,
            'expired_at' => Carbon::parse('2027-06-20 12:00:00')->timestamp,
            'u' => 50 * self::GIB,
            'd' => 70 * self::GIB,
            'balance' => 0,
        ], $overrides));
    }

    public function test_due_cron_reset_restores_plan_quota_and_stays_at_plan_quota(): void
    {
        $plan = $this->createPlan(300);
        $user = $this->createUser($plan, [
            'transfer_enable' => 400 * self::GIB,
        ]);
        User::whereKey($user->id)->update(['next_reset_at' => now()->timestamp - 60]);

        $this->artisan('reset:traffic')->assertExitCode(0);

        $fresh = $user->fresh();
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame(300 * self::GIB, (int) $fresh->transfer_enable);
        $this->assertGreaterThan(now()->timestamp, (int) $fresh->next_reset_at);

        // 下一个周期再次自动重置，继续保持套餐额度 300G 不变
        User::whereKey($user->id)->update([
            'u' => 10 * self::GIB,
            'next_reset_at' => now()->timestamp - 10,
        ]);
        $this->assertTrue(app(TrafficResetService::class)->checkAndReset($user->fresh()));
        $this->assertSame(300 * self::GIB, (int) $user->fresh()->transfer_enable);
    }

    public function test_paid_reset_order_and_admin_manual_reset_restore_plan_quota(): void
    {
        $plan = $this->createPlan(300);
        $user = $this->createUser($plan, [
            'transfer_enable' => 400 * self::GIB,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_RESET_TRAFFIC,
            'period' => Plan::PERIOD_RESET_TRAFFIC,
            'trade_no' => Helper::generateOrderNo(),
            'total_amount' => 500,
            'status' => Order::STATUS_PROCESSING,
        ]);
        (new OrderService($order))->open();

        $fresh = $user->fresh();
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame(300 * self::GIB, (int) $fresh->transfer_enable);

        // 再次手动改为 450G 后，由管理员在后台手动重置流量，同样恢复为 300G
        $fresh->update([
            'transfer_enable' => 450 * self::GIB,
            'u' => 20 * self::GIB,
        ]);
        $this->postJson('/_tests/admin/traffic-reset/reset-user', [
            'user_id' => $user->id,
            'reason' => '测试后台手动重置',
        ])->assertOk();

        $afterManual = $user->fresh();
        $this->assertSame(0, (int) $afterManual->u);
        $this->assertSame(300 * self::GIB, (int) $afterManual->transfer_enable);
    }

    public function test_gift_card_reset_restores_plan_quota_before_applying_bonus_traffic(): void
    {
        $plan = $this->createPlan(300);
        $user = $this->createUser($plan, [
            'transfer_enable' => 400 * self::GIB,
        ]);

        $comboTemplate = GiftCardTemplate::create([
            'name' => '重置加流量卡',
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'rewards' => [
                'reset_package' => true,
                'transfer_enable' => 50 * self::GIB,
            ],
            'admin_id' => 1,
        ]);
        $comboCode = GiftCardCode::create([
            'template_id' => $comboTemplate->id,
            'code' => Str::random(12),
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
        ]);

        (new GiftCardService($comboCode->code))->setUser($user)->redeem();
        $this->assertSame(350 * self::GIB, (int) $user->fresh()->transfer_enable);
        $this->assertSame(0, (int) $user->fresh()->u);

        // 纯重置卡将总额度恢复回套餐的 300G
        $resetTemplate = GiftCardTemplate::create([
            'name' => '纯重置卡',
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'rewards' => ['reset_package' => true],
            'admin_id' => 1,
        ]);
        $resetCode = GiftCardCode::create([
            'template_id' => $resetTemplate->id,
            'code' => Str::random(12),
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
        ]);

        (new GiftCardService($resetCode->code))->setUser($user->fresh())->redeem();
        $this->assertSame(300 * self::GIB, (int) $user->fresh()->transfer_enable);
    }

    public function test_new_purchase_from_expired_old_plan_uses_new_plan_quota(): void
    {
        $oldPlan = $this->createPlan(100, ['name' => '旧套餐']);
        $newPlan = $this->createPlan(300, ['name' => '新套餐']);
        $user = $this->createUser($oldPlan, [
            'transfer_enable' => 150 * self::GIB,
            'expired_at' => now()->timestamp - 3600,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $newPlan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => Helper::generateOrderNo(),
            'total_amount' => 2000,
            'status' => Order::STATUS_PROCESSING,
        ]);
        (new OrderService($order))->open();

        $fresh = $user->fresh();
        $this->assertSame($newPlan->id, (int) $fresh->plan_id);
        $this->assertSame(300 * self::GIB, (int) $fresh->transfer_enable);
        $this->assertSame(0, (int) $fresh->u);
    }
}
