<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VendorOtherPayment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VendorOtherPaymentReportCrudTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('role')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('vendor_other_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->unsignedBigInteger('stall_id')->nullable();
            $table->unsignedBigInteger('section_id')->nullable();
            $table->unsignedBigInteger('rented_id')->nullable();
            $table->string('payer_name')->nullable();
            $table->string('payer_type')->nullable();
            $table->string('payment_type', 50);
            $table->string('or_number', 100)->nullable();
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('status', 20)->default('paid');
            $table->text('remarks')->nullable();
            $table->timestamps();
        });
    }

    public function test_staff_can_create_a_walk_in_payment(): void
    {
        $this->actingAs($this->makeStaff(), 'sanctum')
            ->postJson('/api/vendor-other-payments/staff/payments', [
                'payments' => [[
                    'payer_name' => 'WheelTek',
                    'payer_type' => 'Walk in Vendor',
                    'payment_type' => 'rental_fee',
                    'or_number' => 'OR-100',
                    'amount' => 800,
                    'payment_date' => now()->toDateString(),
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.0.payer_name', 'WheelTek');

        $this->assertDatabaseHas('vendor_other_payments', [
            'payer_name' => 'WheelTek',
            'payer_type' => 'Walk in Vendor',
            'payment_type' => 'rental_fee',
            'status' => 'paid',
        ]);
    }

    public function test_staff_can_record_certification_as_a_walk_in_payment(): void
    {
        $this->actingAs($this->makeStaff(), 'sanctum')
            ->postJson('/api/vendor-other-payments/staff/payments', [
                'payments' => [[
                    'payer_name' => 'Walk-in Customer',
                    'payer_type' => 'Walk in Vendor',
                    'payment_type' => 'certification',
                    'or_number' => 'OR-102',
                    'amount' => 500,
                    'payment_date' => now()->toDateString(),
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.0.payer_type', 'Walk in Vendor')
            ->assertJsonPath('data.0.payment_type', 'certification');

        $this->assertDatabaseHas('vendor_other_payments', [
            'payer_name' => 'Walk-in Customer',
            'payer_type' => 'Walk in Vendor',
            'payment_type' => 'certification',
            'status' => 'paid',
        ]);
    }

    public function test_staff_can_update_payment_details_and_payer_type_when_category_matches(): void
    {
        $payment = $this->createPayment();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/payments/{$payment->id}", [
                'payer_name' => 'WheelTek Driver',
                'payer_type' => 'Driver',
                'payment_type' => 'certification',
                'or_number' => 'OR-101',
                'amount' => 1200,
                'payment_date' => now()->toDateString(),
                'status' => 'paid',
            ])
            ->assertOk()
            ->assertJsonPath('payment.payer_type', 'Driver')
            ->assertJsonPath('payment.payment_type', 'certification');

        $this->assertDatabaseHas('vendor_other_payments', [
            'id' => $payment->id,
            'payer_name' => 'WheelTek Driver',
            'payer_type' => 'Driver',
            'payment_type' => 'certification',
            'or_number' => 'OR-101',
            'amount' => 1200,
        ]);
    }

    public function test_update_rejects_a_payer_type_that_does_not_match_the_payment_category(): void
    {
        $payment = $this->createPayment();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/payments/{$payment->id}", [
                'payer_name' => 'WheelTek',
                'payer_type' => 'Driver',
                'payment_type' => 'rental_fee',
                'or_number' => 'OR-100',
                'amount' => 800,
                'payment_date' => now()->toDateString(),
                'status' => 'paid',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payer_type');

        $this->assertSame('Walk in Vendor', $payment->fresh()->payer_type);
    }

    public function test_staff_can_update_a_certification_payment_to_walk_in_payer_type(): void
    {
        $payment = $this->createPayment([
            'payment_type' => 'certification',
            'payer_type' => 'Driver',
        ]);

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/payments/{$payment->id}", [
                'payer_name' => 'Walk-in Customer',
                'payer_type' => 'Walk in Vendor',
                'payment_type' => 'certification',
                'or_number' => 'OR-103',
                'amount' => 600,
                'payment_date' => now()->toDateString(),
                'status' => 'paid',
            ])
            ->assertOk()
            ->assertJsonPath('payment.payer_type', 'Walk in Vendor')
            ->assertJsonPath('payment.payment_type', 'certification');

        $this->assertDatabaseHas('vendor_other_payments', [
            'id' => $payment->id,
            'payer_type' => 'Walk in Vendor',
            'payment_type' => 'certification',
        ]);
    }

    public function test_staff_can_permanently_delete_an_other_payer_payment(): void
    {
        $payment = $this->createPayment();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Payment deleted successfully.');

        $this->assertDatabaseMissing('vendor_other_payments', ['id' => $payment->id]);
    }

    public function test_report_crud_endpoints_do_not_modify_vendor_payments(): void
    {
        $payment = $this->createPayment([
            'payer_type' => 'Vendor',
            'payment_type' => 'certification',
        ]);

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/payments/{$payment->id}")
            ->assertNotFound();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/payments/{$payment->id}", [
                'payer_name' => 'Vendor payer',
                'payer_type' => 'Driver',
                'payment_type' => 'certification',
                'or_number' => 'OR-100',
                'amount' => 800,
                'payment_date' => now()->toDateString(),
                'status' => 'paid',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('vendor_other_payments', ['id' => $payment->id]);
    }

    public function test_staff_can_update_an_annual_vendor_payment(): void
    {
        $payment = $this->createAnnualPayment();
        $newDate = now()->subDays(1)->toDateString();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/vendor-payments/{$payment->id}", [
                'or_number' => 'OR-202',
                'amount' => 1350,
                'payment_date' => $newDate,
            ])
            ->assertOk()
            ->assertJsonPath('payment.or_number', 'OR-202')
            ->assertJsonPath('payment.amount', '1350.00')
            ->assertJsonPath('payment.payment_date', $newDate);

        $this->assertDatabaseHas('vendor_other_payments', [
            'id' => $payment->id,
            'or_number' => 'OR-202',
            'amount' => 1350,
        ]);
        $this->assertSame($newDate, $payment->fresh()->payment_date->toDateString());
    }

    public function test_update_rejects_duplicate_annual_payments_for_the_same_vendor_and_year(): void
    {
        $payment = $this->createAnnualPayment(['payment_date' => now()->subYear()->toDateString()]);
        $this->createAnnualPayment(['payment_date' => now()->toDateString()]);

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/vendor-payments/{$payment->id}", [
                'or_number' => 'OR-203',
                'amount' => 1300,
                'payment_date' => now()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_date');

        $this->assertSame('OR-100', $payment->fresh()->or_number);
    }

    public function test_staff_can_delete_an_annual_vendor_payment(): void
    {
        $payment = $this->createAnnualPayment();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/vendor-payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Payment deleted successfully.');

        $this->assertDatabaseMissing('vendor_other_payments', ['id' => $payment->id]);
    }

    public function test_staff_can_update_multiple_annual_vendor_payments_together(): void
    {
        $certification = $this->createAnnualPayment();
        $dst = $this->createAnnualPayment(['payment_type' => 'dst', 'or_number' => 'OR-101']);
        $newDate = now()->subDays(1)->toDateString();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/vendor-payments/vendors/42/".now()->year, [
                'payments' => [
                    [
                        'id' => $certification->id,
                        'or_number' => 'OR-202',
                        'amount' => 1350,
                        'payment_date' => $newDate,
                    ],
                    [
                        'id' => $dst->id,
                        'or_number' => 'OR-203',
                        'amount' => 40,
                        'payment_date' => $newDate,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('payments.0.or_number', 'OR-202')
            ->assertJsonPath('payments.1.or_number', 'OR-203');

        $this->assertDatabaseHas('vendor_other_payments', [
            'id' => $certification->id,
            'or_number' => 'OR-202',
            'amount' => 1350,
        ]);
        $this->assertDatabaseHas('vendor_other_payments', [
            'id' => $dst->id,
            'or_number' => 'OR-203',
            'amount' => 40,
        ]);
    }

    public function test_staff_can_delete_selected_annual_vendor_payments_together(): void
    {
        $certification = $this->createAnnualPayment();
        $dst = $this->createAnnualPayment(['payment_type' => 'dst']);
        $olderPayment = $this->createAnnualPayment([
            'payment_type' => 'stall_rights',
            'payment_date' => now()->subYear()->toDateString(),
        ]);
        $otherVendorPayment = $this->createAnnualPayment([
            'vendor_id' => 43,
            'payment_type' => 'dst',
        ]);

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/vendor-payments/vendors/42/".now()->year, [
                'payment_ids' => [$certification->id, $dst->id],
            ])
            ->assertOk()
            ->assertJsonPath('deleted_count', 2);

        $this->assertDatabaseMissing('vendor_other_payments', ['id' => $certification->id]);
        $this->assertDatabaseMissing('vendor_other_payments', ['id' => $dst->id]);
        $this->assertDatabaseHas('vendor_other_payments', ['id' => $olderPayment->id]);
        $this->assertDatabaseHas('vendor_other_payments', ['id' => $otherVendorPayment->id]);
    }

    public function test_annual_vendor_payment_routes_do_not_modify_walk_in_payments(): void
    {
        $payment = $this->createPayment();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/vendor-payments/{$payment->id}")
            ->assertNotFound();

        $this->actingAs($this->makeStaff(), 'sanctum')
            ->putJson("/api/vendor-other-payments/staff/vendor-payments/{$payment->id}", [
                'or_number' => 'OR-204',
                'amount' => 900,
                'payment_date' => now()->toDateString(),
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('vendor_other_payments', ['id' => $payment->id]);
    }

    public function test_non_staff_users_cannot_use_staff_payment_crud_routes(): void
    {
        $payment = $this->createPayment();
        $annualPayment = $this->createAnnualPayment();
        $admin = new User([
            'username' => 'admin-user',
            'email' => 'admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/payments/{$payment->id}")
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/vendor-other-payments/staff/payments', [
                'payments' => [[
                    'payer_name' => 'WheelTek',
                    'payer_type' => 'Walk in Vendor',
                    'payment_type' => 'rental_fee',
                    'or_number' => 'OR-101',
                    'amount' => 100,
                    'payment_date' => now()->toDateString(),
                ]],
            ])
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/vendor-payments/{$annualPayment->id}")
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/vendor-other-payments/staff/vendor-payments/vendors/42/".now()->year, [
                'payment_ids' => [$annualPayment->id],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('vendor_other_payments', ['id' => $payment->id]);
        $this->assertDatabaseHas('vendor_other_payments', ['id' => $annualPayment->id]);
    }

    private function createPayment(array $attributes = []): VendorOtherPayment
    {
        return VendorOtherPayment::create(array_merge([
            'payer_name' => 'WheelTek',
            'payer_type' => 'Walk in Vendor',
            'payment_type' => 'rental_fee',
            'or_number' => 'OR-100',
            'amount' => 800,
            'payment_date' => now()->toDateString(),
            'status' => 'paid',
        ], $attributes));
    }

    private function createAnnualPayment(array $attributes = []): VendorOtherPayment
    {
        return VendorOtherPayment::create(array_merge([
            'vendor_id' => 42,
            'payer_type' => 'Vendor',
            'payment_type' => 'certification',
            'or_number' => 'OR-100',
            'amount' => 1000,
            'payment_date' => now()->toDateString(),
            'status' => 'paid',
        ], $attributes));
    }

    private function makeStaff(): User
    {
        return new User([
            'username' => 'staff-user',
            'email' => 'staff@example.com',
            'password' => 'password123',
            'role' => 'staff',
        ]);
    }
}
