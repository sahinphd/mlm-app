<?php

namespace Tests\Feature;

use App\Models\CreditAccount;
use App\Models\CreditTransaction;
use App\Models\EmiSchedule;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerLookupTest extends TestCase
{
    use RefreshDatabase;

    protected $admin;
    protected $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->customer = User::factory()->create([
            'name' => 'John Customer',
            'email' => 'john@test.com',
            'phone' => '9876543210',
            'role' => 'user',
            'status' => 'active',
        ]);

        $wallet = Wallet::create([
            'user_id' => $this->customer->id,
            'main_balance' => 500,
            'earning_balance' => 100,
            'credit_balance' => 0,
        ]);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'type' => 'credit',
            'source' => 'manual',
            'amount' => 500,
            'reference_id' => 'INIT-500',
            'description' => 'Initial test balance',
        ]);
    }

    public function test_non_admin_cannot_access_customer_lookup(): void
    {
        $response = $this->actingAs($this->customer)->get('/admin/customer-lookup');
        $response->assertStatus(403);
    }

    public function test_admin_can_access_customer_lookup_page(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/customer-lookup');
        $response->assertStatus(200);
        $response->assertSee('Customer Lookup');
    }

    public function test_sidebar_contains_customer_lookup_link(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin');
        $response->assertStatus(200);
        $response->assertSee('Customer Lookup');
        $response->assertSee(route('admin.customer-lookup.index'));
    }

    public function test_customer_lookup_button_not_visible_in_header_for_regular_user_on_dashboard(): void
    {
        $response = $this->actingAs($this->customer)->get('/dashboard');
        $response->assertStatus(200);
        $response->assertDontSee('Customer Lookup');
        $response->assertDontSee(route('admin.customer-lookup.index'));
    }

    public function test_customer_lookup_button_visible_in_header_for_admin(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin');
        $response->assertStatus(200);
        $response->assertSee('Customer Lookup');
        $response->assertSee(route('admin.customer-lookup.index'));
    }

    public function test_dashboard_renders_formatted_referral_link_card(): void
    {
        $response = $this->actingAs($this->customer)->get('/dashboard');
        $response->assertStatus(200);
        $response->assertSee('Your Referral Link');
        $response->assertSee('refLinkInputDash');
        $response->assertSee('copyRefLinkDash()');
        $response->assertSee('shareRefLinkDash()');
        $response->assertSee('WhatsApp');
    }

    public function test_search_by_id_returns_customer_and_transactions(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=' . $this->customer->id);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $this->customer->id,
                    'name' => 'John Customer',
                    'email' => 'john@test.com',
                ],
            ]);

        $this->assertCount(1, $response->json('transactions'));
    }

    public function test_search_by_email_returns_customer(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=john@test.com');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $this->customer->id,
                    'email' => 'john@test.com',
                ],
            ]);
    }

    public function test_search_by_phone_returns_customer(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=9876543210');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $this->customer->id,
                    'phone' => '9876543210',
                ],
            ]);
    }

    public function test_key_up_live_suggestions(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=john&suggest=1');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure([
                'matches' => [
                    '*' => ['id', 'name', 'email', 'phone', 'status', 'avatar_url', 'main_balance_formatted']
                ]
            ]);

        $this->assertEquals('John Customer', $response->json('matches.0.name'));
    }

    public function test_select_customer_by_user_id(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?user_id=' . $this->customer->id);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $this->customer->id,
                    'name' => 'John Customer',
                ],
            ]);
    }

    public function test_search_not_found_returns_404(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=nonexistent@test.com');

        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_admin_can_add_wallet_money(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/add-money', [
            'amount' => 250,
            'note' => 'Test admin deposit',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $this->assertEquals(750, $this->customer->fresh()->wallet->main_balance);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $this->customer->wallet->id,
            'type' => 'credit',
            'amount' => 250,
            'source' => 'manual',
            'description' => 'Test admin deposit',
        ]);
    }

    public function test_admin_can_deduct_shop_amount(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/shop-deduct', [
            'amount' => 200,
            'note' => 'In-store grocery purchase',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $this->assertEquals(300, $this->customer->fresh()->wallet->main_balance);

        $this->assertDatabaseHas('orders', [
            'user_id' => $this->customer->id,
            'total_amount' => 200,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $this->customer->wallet->id,
            'type' => 'debit',
            'amount' => 200,
            'source' => 'purchase',
            'description' => 'In-store grocery purchase',
        ]);
    }

    public function test_shop_deduct_distributes_commissions_to_upline_sponsors(): void
    {
        // Create an active upline sponsor
        $upline = User::factory()->create([
            'role' => 'user',
            'status' => 'active',
        ]);
        $uplineWallet = Wallet::create([
            'user_id' => $upline->id,
            'main_balance' => 0,
            'commission_balance' => 0,
            'earning_balance' => 0,
            'credit_balance' => 0,
        ]);

        // Establish referral hierarchy: customer -> upline
        \Illuminate\Support\Facades\DB::table('referrals')->updateOrInsert(
            ['user_id' => $this->customer->id],
            [
                'parent_id' => $upline->id,
                'referral_code' => 'TESTUPLINE',
                'level_depth' => 1,
            ]
        );

        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/shop-deduct', [
            'amount' => 200,
            'note' => 'Purchase with upline commission',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        // Verify order created
        $order = \App\Models\Order::where('user_id', $this->customer->id)->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertEquals(200, $order->total_amount);

        // Verify repurchase commission record created for upline
        $commission = \App\Models\Commission::where('order_id', $order->id)
            ->where('user_id', $upline->id)
            ->where('from_user_id', $this->customer->id)
            ->where('type', 'repurchase')
            ->first();

        $this->assertNotNull($commission);
        $this->assertGreaterThan(0, $commission->amount);

        // Verify upline wallet commission balance was credited
        $uplineWalletFresh = $uplineWallet->fresh();
        $this->assertEquals($commission->amount, $uplineWalletFresh->commission_balance);
    }

    public function test_admin_cannot_deduct_more_than_available_balance(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/shop-deduct', [
            'amount' => 1000, // available is 500
            'note' => 'Excessive purchase',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertEquals(500, $this->customer->fresh()->wallet->main_balance);
    }

    public function test_admin_can_deduct_shop_amount_with_credit_wallet_when_exceeding_main_balance(): void
    {
        // Give customer an approved credit account with 2000 credit limit
        $ca = CreditAccount::create([
            'user_id' => $this->customer->id,
            'credit_limit' => 2000,
            'used_credit' => 0,
            'available_credit' => 2000,
            'approval_status' => 'approved',
        ]);

        // Customer has 500 in main balance; admin deducts 800 (500 main + 300 credit)
        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/shop-deduct', [
            'amount' => 800,
            'note' => 'Split purchase test',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'main_deducted' => 500,
                'credit_deducted' => 300,
            ]);

        // Wallet balance drained to 0
        $this->assertEquals(0, $this->customer->fresh()->wallet->main_balance);

        // Credit account used 300, available 1700
        $caFresh = $ca->fresh();
        $this->assertEquals(300, $caFresh->used_credit);
        $this->assertEquals(1700, $caFresh->available_credit);

        // Order created with payment_method 'split'
        $this->assertDatabaseHas('orders', [
            'user_id' => $this->customer->id,
            'total_amount' => 800,
            'payment_method' => 'split',
            'status' => 'completed',
        ]);

        // Credit transaction recorded
        $this->assertDatabaseHas('credit_transactions', [
            'credit_account_id' => $ca->id,
            'type' => 'debit',
            'amount' => 300,
        ]);

        // EMI schedules generated for 300 credit portion
        $emiTotal = EmiSchedule::where('user_id', $this->customer->id)->sum('installment_amount');
        $this->assertEquals(300, $emiTotal);
    }

    public function test_admin_cannot_deduct_when_amount_exceeds_main_and_available_credit(): void
    {
        // Credit account with only 200 available credit
        CreditAccount::create([
            'user_id' => $this->customer->id,
            'credit_limit' => 200,
            'used_credit' => 0,
            'available_credit' => 200,
            'approval_status' => 'approved',
        ]);

        // Total available is 500 (main) + 200 (credit) = 700. Admin tries to deduct 850 (short by 150).
        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/shop-deduct', [
            'amount' => 850,
            'note' => 'Over limit attempt',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertStringContainsString('Short by ₹150.00', $response->json('message'));
        $this->assertEquals(500, $this->customer->fresh()->wallet->main_balance);
    }

    public function test_admin_can_update_credit_limit_without_leaving_page(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/update-credit-limit', [
            'credit_limit' => 7500,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $ca = CreditAccount::where('user_id', $this->customer->id)->first();
        $this->assertNotNull($ca);
        $this->assertEquals(7500, $ca->credit_limit);
        $this->assertEquals(7500, $ca->available_credit);
        $this->assertEquals('approved', $ca->approval_status);

        // Audit credit transaction created
        $this->assertDatabaseHas('credit_transactions', [
            'credit_account_id' => $ca->id,
            'type' => 'credit',
            'amount' => 7500,
        ]);

        // Customer response contains updated formatted values
        $this->assertEquals(7500, $response->json('customer.credit_limit'));
        $this->assertEquals(7500, $response->json('customer.available_credit'));
    }

    public function test_admin_can_deduct_full_amount_from_credit_wallet_when_main_balance_is_zero(): void
    {
        // Drain main balance to 0
        $this->customer->wallet->update(['main_balance' => 0]);

        $ca = CreditAccount::create([
            'user_id' => $this->customer->id,
            'credit_limit' => 3000,
            'used_credit' => 0,
            'available_credit' => 3000,
            'approval_status' => 'approved',
        ]);

        $response = $this->actingAs($this->admin)->postJson('/admin/customer-lookup/' . $this->customer->id . '/shop-deduct', [
            'amount' => 450,
            'note' => '100% Credit purchase',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'main_deducted' => 0,
                'credit_deducted' => 450,
            ]);

        $this->assertEquals(0, $this->customer->fresh()->wallet->main_balance);
        $this->assertEquals(450, $ca->fresh()->used_credit);
        $this->assertEquals(2550, $ca->fresh()->available_credit);

        $this->assertDatabaseHas('orders', [
            'user_id' => $this->customer->id,
            'total_amount' => 450,
            'payment_method' => 'credit_wallet',
            'status' => 'completed',
        ]);
    }

    public function test_transactions_paginate_10_by_default_and_support_filters(): void
    {
        // Create 15 transactions
        for ($i = 1; $i <= 15; $i++) {
            \App\Models\WalletTransaction::create([
                'wallet_id' => $this->customer->wallet->id,
                'type' => ($i % 2 === 0) ? 'credit' : 'debit',
                'amount' => 10 * $i,
                'source' => 'manual',
                'description' => 'Tx item #' . $i,
            ]);
        }

        // Test default 10 per page
        $response = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/' . $this->customer->id . '/transactions');
        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'pagination' => [
                    'per_page' => 10,
                ],
            ]);
        $this->assertCount(10, $response->json('transactions'));

        // Test filter by type=credit
        $creditResp = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/' . $this->customer->id . '/transactions?type=credit');
        $creditResp->assertStatus(200);
        foreach ($creditResp->json('transactions') as $tx) {
            $this->assertEquals('Credit', $tx['type']);
        }

        // Test filter by search keyword
        $searchResp = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/' . $this->customer->id . '/transactions?search_tx=' . urlencode('Tx item #5'));
        $searchResp->assertStatus(200);
        $this->assertCount(1, $searchResp->json('transactions'));
    }

    public function test_customer_lookup_handles_bengali_name_without_utf8_errors(): void
    {
        $bengaliUser = User::factory()->create([
            'name' => 'রাহুল দাস',
            'email' => 'rahul.bn@test.com',
            'phone' => '6295409652',
            'role' => 'user',
            'status' => 'active',
        ]);

        Wallet::create([
            'user_id' => $bengaliUser->id,
            'main_balance' => 150,
            'earning_balance' => 0,
            'credit_balance' => 0,
        ]);

        // Search by mobile number (the exact scenario that triggered Malformed UTF-8)
        $phoneSearch = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=6295409652');
        $phoneSearch->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $bengaliUser->id,
                    'name' => 'রাহুল দাস',
                    'initials' => 'রদ',
                    'phone' => '6295409652',
                ],
            ]);

        // Search directly by user_id
        $idSearch = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?user_id=' . $bengaliUser->id);
        $idSearch->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $bengaliUser->id,
                    'initials' => 'রদ',
                ],
            ]);

        // Search by Bengali name
        $nameSearch = $this->actingAs($this->admin)->getJson('/admin/customer-lookup/search?q=' . urlencode('রাহুল'));
        $nameSearch->assertStatus(200)
            ->assertJson([
                'success' => true,
                'customer' => [
                    'id' => $bengaliUser->id,
                    'name' => 'রাহুল দাস',
                ],
            ]);

        // Index page with pre-filled search query should render valid JSON inside Blade
        $indexResp = $this->actingAs($this->admin)->get('/admin/customer-lookup?q=6295409652');
        $indexResp->assertStatus(200);
        $indexResp->assertSee('6295409652', false);
        $indexResp->assertSee("'tel:' + (customer.phone || '').replace", false);
        $indexResp->assertSee('whatsAppUrl(customer.phone)', false);
    }
}
