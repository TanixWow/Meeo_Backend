<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorMonthlyBalanceReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('vendor_details', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('section', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('rate_type')->default('per_sqm');
            $table->decimal('monthly_rate')->nullable();
            $table->decimal('daily_rate')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('stall', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('section_id');
            $table->string('stall_number');
            $table->decimal('daily_rate')->nullable();
            $table->decimal('monthly_rate')->nullable();
            $table->decimal('annual_rate')->nullable();
            $table->boolean('is_monthly')->default(false);
            $table->string('status')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('rented', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id');
            $table->unsignedBigInteger('stall_id');
            $table->decimal('daily_rent')->nullable();
            $table->decimal('monthly_rent')->nullable();
            $table->string('status');
            $table->date('last_payment_date')->nullable();
            $table->date('next_due_date')->nullable();
            $table->integer('missed_days')->default(0);
            $table->decimal('remaining_balance')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id');
            $table->unsignedBigInteger('rented_id')->nullable();
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 10, 2);
            $table->decimal('electricity_amount', 10, 2)->default(0);
            $table->string('or_number')->nullable()->unique();
            $table->date('payment_date');
            $table->integer('missed_days')->default(0);
            $table->integer('advance_days')->default(0);
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedSmallInteger('applied_year');
            $table->unsignedTinyInteger('applied_month');
            $table->decimal('amount', 10, 2);
            $table->timestamps();
        });

        Schema::create('stall_rate_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stall_id');
            $table->decimal('daily_rate')->nullable();
            $table->decimal('monthly_rate')->nullable();
            $table->decimal('annual_rate')->nullable();
            $table->date('effective_from');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_report_subtracts_a_payment_from_its_allocated_past_year_month(): void
    {
        Sanctum::actingAs(new User);
        Carbon::setTestNow('2026-12-04 10:00:00');

        $vendorId = DB::table('vendor_details')->insertGetId([
            'first_name' => 'Test',
            'middle_name' => '',
            'last_name' => 'Vendor',
            'status' => 'active',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $sectionId = DB::table('section')->insertGetId([
            'name' => 'Test Section',
            'rate_type' => 'per_sqm',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $stallId = DB::table('stall')->insertGetId([
            'section_id' => $sectionId,
            'stall_number' => '1',
            'daily_rate' => 10,
            'is_monthly' => false,
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $rentalId = DB::table('rented')->insertGetId([
            'vendor_id' => $vendorId,
            'stall_id' => $stallId,
            'daily_rent' => 10,
            'status' => 'occupied',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'vendor_id' => $vendorId,
            'rented_id' => $rentalId,
            'payment_type' => 'partial',
            'amount' => 100,
            'payment_date' => '2026-02-15',
            'status' => 'collected',
            'created_at' => '2026-02-15 00:00:00',
            'updated_at' => '2026-02-15 00:00:00',
        ]);
        DB::table('payment_allocations')->insert([
            'payment_id' => $paymentId,
            'applied_year' => 2025,
            'applied_month' => 1,
            'amount' => 100,
            'created_at' => '2026-02-15 00:00:00',
            'updated_at' => '2026-02-15 00:00:00',
        ]);

        $this->getJson('/api/vendor-monthly-balances?year=2025')
            ->assertOk()
            ->assertJsonPath('vendors.0.jan', 210)
            ->assertJsonPath('vendors.0.feb', 280);
    }

    public function test_selected_month_payment_keeps_receipt_date_separate_from_rent_month(): void
    {
        Sanctum::actingAs(new User);
        Carbon::setTestNow('2026-12-04 10:00:00');

        $vendorId = DB::table('vendor_details')->insertGetId([
            'first_name' => 'Test',
            'middle_name' => '',
            'last_name' => 'Vendor',
            'status' => 'active',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $sectionId = DB::table('section')->insertGetId([
            'name' => 'Test Section',
            'rate_type' => 'per_sqm',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $stallId = DB::table('stall')->insertGetId([
            'section_id' => $sectionId,
            'stall_number' => '1',
            'daily_rate' => 10,
            'is_monthly' => false,
            'status' => 'occupied',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);
        $rentalId = DB::table('rented')->insertGetId([
            'vendor_id' => $vendorId,
            'stall_id' => $stallId,
            'daily_rent' => 10,
            'status' => 'occupied',
            'missed_days' => 0,
            'remaining_balance' => 0,
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);

        $this->postJson("/api/vendor-payments/selected-months/{$vendorId}", [
            'applied_year' => 2026,
            'selected_months' => [10],
            'rental_ids' => [$rentalId],
            'or_number' => 'OR-DEC-2026-1',
            'payment_date' => '2026-12-04',
            'custom_amount' => null,
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_date', '2026-12-04')
            ->assertJsonPath('applied_year', 2026)
            ->assertJsonPath('selected_months', [10]);

        $this->assertDatabaseHas('payments', [
            'rented_id' => $rentalId,
            'or_number' => 'OR-DEC-2026-1',
            'amount' => 300,
        ]);
        $payment = DB::table('payments')->where('or_number', 'OR-DEC-2026-1')->first();
        $this->assertSame('2026-12-04', Carbon::parse($payment->payment_date)->toDateString());
        $this->assertDatabaseHas('payment_allocations', [
            'applied_year' => 2026,
            'applied_month' => 11,
            'amount' => 300,
        ]);

        $this->getJson('/api/vendor-monthly-balances?year=2026')
            ->assertOk()
            ->assertJsonPath('vendors.0.nov', 0)
            ->assertJsonPath('vendors.0.dec', 310);
    }

    public function test_mobile_vendor_balance_returns_unpaid_daily_dates_through_today(): void
    {
        $collector = new User;
        $collector->role = 'collector';
        Sanctum::actingAs($collector);
        Carbon::setTestNow('2026-03-05 10:00:00');

        $vendorId = DB::table('vendor_details')->insertGetId([
            'first_name' => 'Test',
            'middle_name' => '',
            'last_name' => 'Vendor',
            'status' => 'active',
            'created_at' => '2026-03-01 00:00:00',
            'updated_at' => '2026-03-01 00:00:00',
        ]);
        $sectionId = DB::table('section')->insertGetId([
            'name' => 'Test Section',
            'rate_type' => 'per_sqm',
            'created_at' => '2026-03-01 00:00:00',
            'updated_at' => '2026-03-01 00:00:00',
        ]);
        $stallId = DB::table('stall')->insertGetId([
            'section_id' => $sectionId,
            'stall_number' => '1',
            'daily_rate' => 10,
            'is_monthly' => false,
            'status' => 'occupied',
            'created_at' => '2026-03-01 00:00:00',
            'updated_at' => '2026-03-01 00:00:00',
        ]);
        $rentalId = DB::table('rented')->insertGetId([
            'vendor_id' => $vendorId,
            'stall_id' => $stallId,
            'daily_rent' => 10,
            'status' => 'occupied',
            'created_at' => '2026-03-01 00:00:00',
            'updated_at' => '2026-03-01 00:00:00',
        ]);
        DB::table('payments')->insert([
            'vendor_id' => $vendorId,
            'rented_id' => $rentalId,
            'payment_type' => 'daily',
            'amount' => 20,
            'payment_date' => '2026-03-02',
            'status' => 'collected',
            'created_at' => '2026-03-02 00:00:00',
            'updated_at' => '2026-03-02 00:00:00',
        ]);

        $this->getJson("/api/mobile/vendor-balances/{$vendorId}?year=2026")
            ->assertOk()
            ->assertJsonCount(2, 'vendor.monthly_balances.2.paid_days')
            ->assertJsonPath('vendor.monthly_balances.2.paid_days.0.date', '2026-03-01')
            ->assertJsonPath('vendor.monthly_balances.2.paid_days.1.date', '2026-03-02')
            ->assertJsonCount(3, 'vendor.monthly_balances.2.unpaid_days')
            ->assertJsonPath('vendor.monthly_balances.2.unpaid_days.0.date', '2026-03-03')
            ->assertJsonPath('vendor.monthly_balances.2.unpaid_days.2.date', '2026-03-05');
    }
}
