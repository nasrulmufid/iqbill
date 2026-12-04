<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Carbon::setTestNow();
});

test('Dashboard New Customers chart aggregates current and previous months accurately in WIB', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 4, 10, 0, 0, 'Asia/Jakarta'));

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    $createCustomerAt = static function (string $code, string $name, Carbon $timestamp): Customer {
        $customer = Customer::query()->create([
            'customer_code' => $code,
            'full_name' => $name,
            'phone_whatsapp' => '628120000'.substr($code, -3),
            'installation_address' => 'Jl. IQBill Test',
        ]);

        // Force exact created_at timestamp for deterministic monthly bucketing
        $customer->forceFill([
            'created_at' => $timestamp->copy()->timezone(config('app.timezone')),
            'updated_at' => $timestamp->copy()->timezone(config('app.timezone')),
        ])->saveQuietly();

        return $customer;
    };

    // Current month (Dec 2026): 1 customer on Dec 1 + 1 customer on Dec 2 => total 2 across 2 active days
    $createCustomerAt('IQ-2612001', 'Pelanggan Des 1', Carbon::create(2026, 12, 1, 9, 0, 0, 'Asia/Jakarta'));
    $createCustomerAt('IQ-2612002', 'Pelanggan Des 2', Carbon::create(2026, 12, 2, 15, 30, 0, 'Asia/Jakarta'));

    // Previous month (Nov 2026): 2 customers on Nov 10 + 1 customer on Nov 20 => total 3 across 2 active days
    $createCustomerAt('IQ-2611001', 'Pelanggan Nov 1', Carbon::create(2026, 11, 10, 10, 0, 0, 'Asia/Jakarta'));
    $createCustomerAt('IQ-2611002', 'Pelanggan Nov 2', Carbon::create(2026, 11, 10, 14, 0, 0, 'Asia/Jakarta'));
    $createCustomerAt('IQ-2611003', 'Pelanggan Nov 3', Carbon::create(2026, 11, 20, 11, 0, 0, 'Asia/Jakarta'));

    // Start of 12-month window (Jan 2026): 1 customer
    $createCustomerAt('IQ-2601001', 'Pelanggan Jan 1', Carbon::create(2026, 1, 5, 8, 0, 0, 'Asia/Jakarta'));

    // Outside 12-month window (Dec 2025): excluded from 12M chart buckets, included in totalCustomers
    $createCustomerAt('IQ-2512001', 'Pelanggan Lama', Carbon::create(2025, 12, 28, 12, 0, 0, 'Asia/Jakarta'));

    $response = $this->actingAs($admin)->get(route('admin.dashboard'));

    $response->assertOk()
        ->assertSee('New Customers')
        ->assertSee('window.dashboardNewCustomersChart', false)
        ->assertSee(route('admin.customers.index'));

    $monthlyNewCustomers = collect($response->viewData('monthlyNewCustomers'));
    expect($monthlyNewCustomers)->toHaveCount(12)
        ->and($response->viewData('totalCustomers'))->toBe(7);

    $dec2026 = $monthlyNewCustomers->firstWhere('key', '2026-12');
    $nov2026 = $monthlyNewCustomers->firstWhere('key', '2026-11');
    $oct2026 = $monthlyNewCustomers->firstWhere('key', '2026-10');
    $jan2026 = $monthlyNewCustomers->firstWhere('key', '2026-01');

    expect($dec2026['count'])->toBe(2)
        ->and($dec2026['active_days'])->toBe(2)
        ->and($dec2026['is_current'])->toBeTrue()
        ->and($dec2026['full_label'])->toBe('Dec 2026')
        ->and($nov2026['count'])->toBe(3)
        ->and($nov2026['active_days'])->toBe(2)
        ->and($nov2026['is_current'])->toBeFalse()
        ->and($oct2026['count'])->toBe(0)
        ->and($oct2026['active_days'])->toBe(0)
        ->and($jan2026['count'])->toBe(1)
        ->and($jan2026['active_days'])->toBe(1);
});

test('Dashboard New Customers chart respects Asia/Jakarta month boundary and role-based links', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 4, 10, 0, 0, 'Asia/Jakarta'));

    $finance = User::factory()->create([
        'role' => UserRole::Finance,
        'is_active' => true,
        'must_change_password' => false,
    ]);

    // 2026-12-01 00:30 WIB is 2026-11-30 17:30 UTC -> must still bucket into 2026-12 WIB
    $wibBoundaryCustomer = Customer::query()->create([
        'customer_code' => 'IQ-2612999',
        'full_name' => 'Boundary WIB Customer',
        'phone_whatsapp' => '6281299999999',
        'installation_address' => 'Jl. Batas Waktu',
    ]);
    $wibBoundaryCustomer->forceFill([
        'created_at' => Carbon::create(2026, 12, 1, 0, 30, 0, 'Asia/Jakarta')->timezone(config('app.timezone')),
        'updated_at' => Carbon::create(2026, 12, 1, 0, 30, 0, 'Asia/Jakarta')->timezone(config('app.timezone')),
    ])->saveQuietly();

    $response = $this->actingAs($finance)->get(route('admin.dashboard'));

    $response->assertOk()
        ->assertSee('New Customers')
        ->assertDontSee('href="'.route('admin.customers.index').'"', false);

    $monthlyNewCustomers = collect($response->viewData('monthlyNewCustomers'));
    expect($monthlyNewCustomers->firstWhere('key', '2026-12')['count'])->toBe(1)
        ->and($monthlyNewCustomers->firstWhere('key', '2026-11')['count'])->toBe(0);
});
