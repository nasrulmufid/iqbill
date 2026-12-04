<?php

declare(strict_types=1);

use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\MikrotikRouter;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Mikrotik\MikrotikProvisioningService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

test('Package stores burst limit parameters, formats exact MikroTik rate-limit, and displays it on Packages page', function () {
    $noc = User::factory()->create(['role' => UserRole::Noc, 'is_active' => true, 'must_change_password' => false]);

    $this->actingAs($noc)
        ->post(route('admin.packages.store'), [
            'code' => 'HOME-7M-BURST',
            'name' => 'Home 7M Burst',
            'service_type' => 'pppoe',
            'mikrotik_profile_name' => 'prof-7m-burst',
            'speed_download_mbps' => 7,
            'speed_upload_mbps' => 7,
            'burst_enabled' => '1',
            'burst_limit_download' => '11m',
            'burst_limit_upload' => '11m',
            'burst_threshold_download' => '5250k',
            'burst_threshold_upload' => '5250k',
            'burst_time_download' => 53,
            'burst_time_upload' => 53,
            'priority' => 8,
            'min_limit_download' => '875k',
            'min_limit_upload' => '875k',
            'price' => 150000,
            'tax_rate' => 0,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $pkg = Package::query()->where('code', 'HOME-7M-BURST')->firstOrFail();

    expect($pkg->burst_enabled)->toBeTrue()
        ->and($pkg->burst_limit_download)->toBe('11M')
        ->and($pkg->burst_threshold_download)->toBe('5250K')
        ->and($pkg->min_limit_download)->toBe('875K')
        ->and($pkg->mikrotikRateLimit())->toBe('7M/7M 11M/11M 5250K/5250K 53/53 8 875K/875K');

    $this->actingAs($noc)
        ->get(route('admin.packages.index'))
        ->assertOk()
        ->assertSee('7M/7M 11M/11M 5250K/5250K 53/53 8 875K/875K')
        ->assertSee('Enable MikroTik Burst Limit')
        ->assertSee('Auto-Calculate Burst');
});

test('Asymmetric download/upload burst rate-limit follows MikroTik rx/tx (upload/download) convention', function () {
    $pkg = Package::query()->create([
        'code' => 'HOME-20M-ASYM',
        'name' => 'Home 20M/10M Burst',
        'service_type' => 'pppoe',
        'mikrotik_profile_name' => 'prof-20m-asym',
        'speed_download_mbps' => 20,
        'speed_upload_mbps' => 10,
        'burst_enabled' => true,
        'burst_limit_download' => '30M',
        'burst_limit_upload' => '15M',
        'burst_threshold_download' => '15M',
        'burst_threshold_upload' => '7500K',
        'burst_time_download' => 30,
        'burst_time_upload' => 20,
        'priority' => 6,
        'min_limit_download' => '2500K',
        'min_limit_upload' => '1250K',
        'price' => 250000,
    ]);

    expect($pkg->mikrotikRateLimit())->toBe('10M/20M 15M/30M 7500K/15M 20/30 6 1250K/2500K');
});

test('MikroTik profile provisioning pushes full burst rate-limit to RouterOS and updating burst marks subscriptions pending sync', function () {
    $noc = User::factory()->create(['role' => UserRole::Noc, 'is_active' => true, 'must_change_password' => false]);

    $router = MikrotikRouter::query()->create([
        'name' => 'NAS-BURST',
        'ros_version_type' => 'v7',
        'host' => '10.60.0.1',
        'rest_port' => 80,
        'use_ssl' => false,
        'username' => 'admin',
        'password_encrypted' => 'pass',
        'is_active' => true,
    ]);

    $pkg = Package::query()->create([
        'code' => 'BURST-7M',
        'name' => 'Burst 7M',
        'service_type' => 'pppoe',
        'mikrotik_profile_name' => 'prof-burst-7m',
        'speed_download_mbps' => 7,
        'speed_upload_mbps' => 7,
        'burst_enabled' => true,
        'burst_limit_download' => '11M',
        'burst_limit_upload' => '11M',
        'burst_threshold_download' => '5250K',
        'burst_threshold_upload' => '5250K',
        'burst_time_download' => 53,
        'burst_time_upload' => 53,
        'priority' => 8,
        'min_limit_download' => '875K',
        'min_limit_upload' => '875K',
        'price' => 150000,
    ]);

    $customer = Customer::query()->create([
        'customer_code' => 'IQ-BST-001',
        'full_name' => 'Burst Customer',
        'phone_whatsapp' => '628123000999',
        'installation_address' => 'Jl. Burst 1',
    ]);

    $sub = Subscription::query()->create([
        'customer_id' => $customer->id,
        'package_id' => $pkg->id,
        'mikrotik_router_id' => $router->id,
        'service_username' => 'burst.user',
        'service_password_encrypted' => 'pw',
        'billing_day' => 1,
        'next_billing_date' => '2026-12-30',
        'status' => SubscriptionStatus::Active,
        'mikrotik_sync_status' => 'synced',
    ]);

    Http::fake(function (HttpClientRequest $request) {
        return match ($request->url()) {
            'http://10.60.0.1/rest/ppp/profile/print' => Http::response([], 200),
            'http://10.60.0.1/rest/ppp/profile/add' => Http::response(['.id' => '*P1'], 200),
            'http://10.60.0.1/rest/ppp/secret/print' => Http::response([], 200),
            'http://10.60.0.1/rest/ppp/secret/add' => Http::response(['.id' => '*S1'], 200),
            'http://10.60.0.1/rest/ppp/active/print' => Http::response([], 200),
            default => Http::response([], 200),
        };
    });

    $result = app(MikrotikProvisioningService::class)->executeForSubscription($sub, 'sync_secret', 'manual_noc');
    expect($result['ok'])->toBeTrue();

    Http::assertSent(function (HttpClientRequest $request): bool {
        if ($request->method() !== 'POST' || $request->url() !== 'http://10.60.0.1/rest/ppp/profile/add') {
            return false;
        }

        $payload = $request->data();

        return ($payload['name'] ?? null) === 'prof-burst-7m'
            && ($payload['rate-limit'] ?? null) === '7M/7M 11M/11M 5250K/5250K 53/53 8 875K/875K';
    });

    // Updating only burst_time_download must trigger pending MikroTik sync on active subscriptions
    $this->actingAs($noc)
        ->put(route('admin.packages.update', $pkg), [
            'editing_package_id' => $pkg->id,
            'code' => 'BURST-7M',
            'name' => 'Burst 7M',
            'service_type' => 'pppoe',
            'mikrotik_profile_name' => 'prof-burst-7m',
            'speed_download_mbps' => 7,
            'speed_upload_mbps' => 7,
            'burst_enabled' => '1',
            'burst_limit_download' => '11M',
            'burst_limit_upload' => '11M',
            'burst_threshold_download' => '5250K',
            'burst_threshold_upload' => '5250K',
            'burst_time_download' => 40,
            'burst_time_upload' => 40,
            'priority' => 8,
            'min_limit_download' => '875K',
            'min_limit_upload' => '875K',
            'price' => 150000,
            'tax_rate' => 0,
            'is_active' => '1',
        ])
        ->assertRedirect();

    expect($pkg->fresh()->mikrotikRateLimit())->toBe('7M/7M 11M/11M 5250K/5250K 40/40 8 875K/875K')
        ->and($sub->fresh()->mikrotik_sync_status)->toBe('pending')
        ->and($sub->fresh()->mikrotik_pending_action)->toBe('sync_secret');

    // Disabling burst clears burst columns and reverts to plain max-limit
    $this->actingAs($noc)
        ->put(route('admin.packages.update', $pkg), [
            'editing_package_id' => $pkg->id,
            'code' => 'BURST-7M',
            'name' => 'Burst 7M',
            'service_type' => 'pppoe',
            'mikrotik_profile_name' => 'prof-burst-7m',
            'speed_download_mbps' => 7,
            'speed_upload_mbps' => 7,
            'price' => 150000,
            'tax_rate' => 0,
            'is_active' => '1',
        ])
        ->assertRedirect();

    expect($pkg->fresh()->burst_enabled)->toBeFalse()
        ->and($pkg->fresh()->burst_limit_download)->toBeNull()
        ->and($pkg->fresh()->mikrotikRateLimit())->toBe('7M/7M');
});

test('Burst validation enforces RouterOS rate constraints and rejects malformed rate strings', function () {
    $noc = User::factory()->create(['role' => UserRole::Noc, 'is_active' => true, 'must_change_password' => false]);

    // 1. Burst limit < max limit, threshold > max limit, min_limit > max limit
    $this->actingAs($noc)
        ->post(route('admin.packages.store'), [
            'code' => 'BAD-BURST-1',
            'name' => 'Invalid Burst Constraints',
            'service_type' => 'pppoe',
            'mikrotik_profile_name' => 'prof-bad-1',
            'speed_download_mbps' => 10,
            'speed_upload_mbps' => 10,
            'burst_enabled' => '1',
            'burst_limit_download' => '8M',
            'burst_limit_upload' => '8M',
            'burst_threshold_download' => '12M',
            'burst_threshold_upload' => '12M',
            'burst_time_download' => 30,
            'burst_time_upload' => 30,
            'priority' => 8,
            'min_limit_download' => '15M',
            'min_limit_upload' => '15M',
            'price' => 150000,
            'tax_rate' => 0,
        ])
        ->assertSessionHasErrors([
            'burst_limit_download',
            'burst_limit_upload',
            'burst_threshold_download',
            'burst_threshold_upload',
            'min_limit_download',
            'min_limit_upload',
        ]);

    // 2. Malformed rate token (injection / invalid unit)
    $this->actingAs($noc)
        ->post(route('admin.packages.store'), [
            'code' => 'BAD-BURST-2',
            'name' => 'Malformed Rate Token',
            'service_type' => 'pppoe',
            'mikrotik_profile_name' => 'prof-bad-2',
            'speed_download_mbps' => 10,
            'speed_upload_mbps' => 10,
            'burst_enabled' => '1',
            'burst_limit_download' => '15M;drop',
            'burst_limit_upload' => '15Mbps',
            'burst_threshold_download' => '7500K',
            'burst_threshold_upload' => '7500K',
            'burst_time_download' => 30,
            'burst_time_upload' => 30,
            'price' => 150000,
            'tax_rate' => 0,
        ])
        ->assertSessionHasErrors([
            'burst_limit_download',
            'burst_limit_upload',
        ]);
});
