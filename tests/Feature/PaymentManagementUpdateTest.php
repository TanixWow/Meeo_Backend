<?php

namespace Tests\Feature;

use App\Models\Payments;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentManagementUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rented_id')->nullable();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->unsignedBigInteger('event_vendor_id')->nullable();
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->decimal('electricity_amount', 10, 2)->default(0);
            $table->string('or_number')->nullable();
            $table->date('payment_date')->nullable();
            $table->unsignedInteger('missed_days')->default(0);
            $table->unsignedInteger('advance_days')->default(0);
            $table->string('status')->nullable();
            $table->unsignedBigInteger('activity_id')->nullable();
            $table->unsignedBigInteger('stall_id')->nullable();
            $table->timestamps();
        });
    }

    public function test_admin_can_update_the_electricity_amount(): void
    {
        $payment = $this->createPayment();

        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->putJson("/api/payments/{$payment->id}", [
                'electricity_amount' => 135.50,
            ])
            ->assertOk()
            ->assertJsonPath('payment.electricity_amount', '135.50');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'electricity_amount' => 135.50,
        ]);
    }

    public function test_electricity_amount_cannot_be_negative(): void
    {
        $payment = $this->createPayment();

        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->putJson("/api/payments/{$payment->id}", [
                'electricity_amount' => -1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('electricity_amount');

        $this->assertSame('25.00', $payment->fresh()->electricity_amount);
    }

    private function createPayment(): Payments
    {
        return Payments::create([
            'payment_type' => 'daily',
            'amount' => 500,
            'electricity_amount' => 25,
            'payment_date' => now()->toDateString(),
            'status' => 'paid',
        ]);
    }

    private function makeAdmin(): User
    {
        return new User([
            'username' => 'admin-user',
            'email' => 'admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
        ]);
    }
}
