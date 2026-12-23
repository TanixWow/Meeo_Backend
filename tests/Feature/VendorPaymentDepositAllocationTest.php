<?php

namespace Tests\Feature;

use App\Http\Controllers\VendorPaymentController;
use App\Models\PaymentAllocation;
use App\Models\Payments;
use App\Models\Rented;
use App\Models\Stalls;
use App\Services\StallRateHistoryService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class VendorPaymentDepositAllocationTest extends TestCase
{
    public function test_monthly_balances_include_paid_payments_when_identifying_deposit_and_arrears(): void
    {
        $rateHistoryService = \Mockery::mock(StallRateHistoryService::class);
        $rateHistoryService->shouldReceive('getDailyRentForRentalDate')->andReturn(150.0);

        $rental = new Rented(['status' => 'occupied']);
        $rental->setAttribute('created_at', Carbon::parse('2026-01-01'));
        $rental->setRelation('stall', new Stalls(['is_monthly' => false]));
        $rental->setRelation('payments', collect([
            $this->makePayment(1, '2026-01-15', 4500, 'paid'),
            $this->makePayment(2, '2026-02-15', 5000, 'collected'),
        ]));

        $controller = new VendorPaymentController($rateHistoryService);
        $method = new \ReflectionMethod($controller, 'calculateMonthlyBalancesForRentalOptimized');
        $method->setAccessible(true);

        $balances = $method->invoke($controller, $rental, 2026);

        $this->assertSame(150.0, $balances[0]['balance']);
        $this->assertSame(800.0, $balances[1]['deposit']);
    }

    public function test_a_deposit_applied_to_an_earlier_month_does_not_count_as_paid_today(): void
    {
        $controller = new VendorPaymentController(
            \Mockery::mock(StallRateHistoryService::class)
        );
        $method = new \ReflectionMethod($controller, 'hasPaymentAppliedToday');
        $method->setAccessible(true);
        $today = Carbon::parse('2026-12-21');

        $depositPayment = $this->makePayment(3, '2026-12-21', 150, 'collected');
        $depositPayment->setRelation('allocations', collect([
            PaymentAllocation::make([
                'applied_year' => 2026,
                'applied_month' => 1,
                'amount' => 150,
            ]),
        ]));

        $currentMonthPayment = $this->makePayment(4, '2026-12-21', 150, 'collected');
        $currentMonthPayment->setRelation('allocations', collect([
            PaymentAllocation::make([
                'applied_year' => 2026,
                'applied_month' => 12,
                'amount' => 150,
            ]),
        ]));

        $this->assertFalse($method->invoke($controller, collect([$depositPayment]), $today));
        $this->assertTrue($method->invoke($controller, collect([$currentMonthPayment]), $today));
    }

    private function makePayment(int $id, string $date, float $amount, string $status): Payments
    {
        $payment = new Payments([
            'payment_date' => $date,
            'amount' => $amount,
            'payment_type' => 'partial',
            'status' => $status,
        ]);
        $payment->setAttribute('id', $id);
        $payment->setRelation('allocations', collect());

        return $payment;
    }
}
