<?php

namespace Tests\Feature;

use App\Models\CommerceOffer;
use App\Models\CommerceOrder;
use App\Models\CommercePlan;
use App\Models\CommerceRelease;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Services\CommerceService;
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PayOS\Models\V2\PaymentRequests\CreatePaymentLinkResponse;
use PayOS\Models\V2\PaymentRequests\PaymentLink;
use PayOS\Models\V2\PaymentRequests\PaymentLinkStatus;
use PayOS\PayOS;
use PayOS\Resources\V2\PaymentRequests\PaymentRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\Support\ScoringFormBuilder;
use Tests\TestCase;

class CommerceTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $admin;

    private CommerceService $commerce;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['commerce.enabled' => true, 'commerce.payments_enabled' => false]);
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $this->student = User::factory()->create(['role' => 'student', 'email_verified_at' => now()]);
        $this->student->forceFill(['token_balance' => 2000])->save();
        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $this->commerce = app(CommerceService::class);
    }

    private function offer(string $title = 'Center practice test', bool $public = true): CommerceOffer
    {
        $test = ScoringFormBuilder::normalFull($title);
        $test->forceFill(['created_by' => $this->admin->id, 'is_public' => $public])->save();
        $ids = $test->sections()->with('modules.questions')->get()->flatMap->modules->flatMap->questions->pluck('id')->unique();
        DB::table('questions')->whereIn('id', $ids)->update(['is_complete' => true]);
        DB::table('question_explanations')->insert($ids->map(fn ($id) => ['question_id' => $id, 'explanation' => 'Worked explanation.', 'created_at' => now(), 'updated_at' => now()])->all());
        $passage = Passage::create(['content' => 'A short source passage for the Reading and Writing fixture.']);
        DB::table('questions')->whereIn('id', $ids)->update(['skill_domain' => 'algebra']);
        DB::table('questions')->whereIn('id', $ids)->where('section_type', 'reading_writing')->update(['passage_id' => $passage->id, 'skill_domain' => 'craft_and_structure']);

        return CommerceOffer::create(['test_id' => $test->id, 'listed' => true, 'is_free' => false])->refresh();
    }

    /** @param array<string, mixed> $overrides */
    private function buy(CommerceOffer $offer, string $kind = 'lifetime', array $overrides = []): CommerceOrder
    {
        return $this->commerce->purchase($this->student, array_merge(['kind' => $kind, 'method' => 'tokens', 'offer_id' => $offer->id, 'idempotency_key' => (string) Str::uuid()], $overrides));
    }

    /** @return array<string, mixed> */
    private function checkout(CommerceOffer $offer): array
    {
        return ['kind' => 'lifetime', 'method' => 'tokens', 'offer_id' => $offer->id, 'idempotency_key' => (string) Str::uuid()];
    }

    /** @return array<string, array{string, int}> */
    public static function reviewProducts(): array
    {
        return ['lifetime' => ['lifetime', 49], 'pass' => ['attempt', 20], 'plan' => ['plan', 249], 'top-up' => ['topup', 50]];
    }

    #[DataProvider('reviewProducts')]
    public function test_review_quotes_products_without_creating_orders_or_charging(string $kind, int $tokens): void
    {
        $selection = ['kind' => $kind];
        if ($kind === 'plan') {
            $this->release('2026-12');
            $plan = CommercePlan::where('months', 3)->firstOrFail();
            $plan->update(['listed' => true]);
            $selection['plan_id'] = $plan->id;
        } elseif ($kind === 'topup') {
            $selection['amount_vnd'] = 50000;
        } else {
            $selection['offer_id'] = $this->offer()->id;
        }
        $this->actingAs($this->student)->get(route('commerce.checkout', $selection))
            ->assertOk()->assertSee('Review your purchase')->assertViewHas('tokens', $tokens);
        $this->assertSame(2000, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_orders', 0);
        $this->assertDatabaseCount('commerce_token_entries', 0);
    }

    public function test_sign_in_retains_the_selected_product_and_kind(): void
    {
        $offer = $this->offer();
        $selection = route('commerce.checkout', ['kind' => 'attempt', 'offer_id' => $offer->id]);
        $this->get($selection)->assertRedirect(route('signin'))->assertSessionHas('url.intended', $selection);
        $this->postJson(route('signin'), ['email' => $this->student->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('redirect', $selection);
        $this->get($selection)->assertOk()->assertViewHas('kind', 'attempt')->assertViewHas('tokens', 20);
    }

    public function test_review_explains_a_shortfall_before_any_charge(): void
    {
        $offer = $this->offer();
        $this->student->forceFill(['token_balance' => 1])->save();
        $this->actingAs($this->student)->get(route('commerce.checkout', ['kind' => 'lifetime', 'offer_id' => $offer->id]))
            ->assertOk()->assertSeeText('You need 48 more tokens.')->assertSeeText('Contact the center for token support.');
        $this->assertDatabaseCount('commerce_orders', 0);
    }

    public function test_trial_guest_keeps_checkout_selection_and_completed_trial_after_sign_in(): void
    {
        $offer = $this->offer();
        $guest = User::factory()->create(['is_guest' => true, 'role' => 'student', 'email_verified_at' => now()]);
        $trial = UserTest::create([
            'user_id' => $guest->id, 'test_id' => $offer->test_id, 'status' => 'completed',
            'completed_at' => now(), 'is_public_trial' => true,
        ]);
        $selection = route('commerce.checkout', ['kind' => 'lifetime', 'offer_id' => $offer->id]);
        $this->actingAs($guest)->get($selection)->assertRedirect(route('signin'))->assertSessionHas('url.intended', $selection);
        $this->assertGuest();
        $this->postJson(route('signin'), ['email' => $this->student->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('redirect', $selection);
        $this->assertSame((int) $this->student->id, (int) $trial->fresh()->user_id);
        $this->get($selection)->assertOk();
        $this->assertDatabaseCount('commerce_orders', 0);
    }

    public function test_email_verification_returns_to_checkout_without_charging(): void
    {
        $offer = $this->offer();
        $this->student->forceFill(['email_verified_at' => null])->save();
        $selection = route('commerce.checkout', ['kind' => 'attempt', 'offer_id' => $offer->id]);
        $this->actingAs($this->student)->get($selection)->assertRedirect(route('verify.email.notice'))
            ->assertSessionHas('url.intended', $selection);
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(15), [
            'id' => $this->student->id, 'hash' => sha1($this->student->getEmailForVerification()),
        ]);
        $this->get($url)->assertOk()->assertViewHas('continueUrl', $selection);
        $this->get($selection)->assertOk()->assertViewHas('kind', 'attempt');
        $this->assertDatabaseCount('commerce_orders', 0);
    }

    public function test_changed_price_requires_another_review_before_charging(): void
    {
        $offer = $this->offer();
        $selection = route('commerce.checkout', ['kind' => 'lifetime', 'offer_id' => $offer->id]);
        $this->actingAs($this->student)->get($selection)->assertOk()->assertViewHas('tokens', 49);
        $offer->update(['lifetime_tokens' => 60]);
        $this->postJson(route('commerce.purchase'), $this->checkout($offer) + ['quoted_tokens' => 49])->assertConflict();
        $this->assertSame(2000, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_orders', 0);
        $this->get($selection)->assertOk()->assertViewHas('tokens', 60);
        $this->post(route('commerce.purchase'), $this->checkout($offer) + ['quoted_tokens' => 60])->assertRedirect();
        $order = CommerceOrder::firstOrFail();
        $this->get(route('commerce.orders.show', $order->ulid))->assertOk()
            ->assertSee(route('home.practice', ['test_id' => $offer->test_id]), false);
        $this->assertSame(1940, (int) $this->student->fresh()->token_balance);
    }

    public function test_lifetime_purchase_records_one_debit_and_permanent_access(): void
    {
        $offer = $this->offer();
        $input = $this->checkout($offer);
        $order = $this->commerce->purchase($this->student, $input);
        $again = $this->commerce->purchase($this->student, $input);
        $this->assertSame($order->id, $again->id);
        $this->assertSame('paid', $order->status);
        $this->assertSame(1951, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_token_entries', 1);
        $this->assertDatabaseCount('commerce_accesses', 1);
        $this->travel(20)->years();
        $this->assertTrue($this->commerce->hasAccess($this->student, $offer));
    }

    public function test_reusing_a_purchase_key_for_a_different_product_is_rejected(): void
    {
        $offer = $this->offer();
        $input = $this->checkout($offer);
        $this->commerce->purchase($this->student, $input);
        $input['kind'] = 'attempt';
        $this->actingAs($this->student)->postJson(route('commerce.purchase'), $input)->assertStatus(409);
        $this->assertDatabaseCount('commerce_orders', 1);
    }

    public function test_insufficient_balance_rolls_back_order_ledger_and_access(): void
    {
        $offer = $this->offer();
        $this->student->forceFill(['token_balance' => 1])->save();
        $this->actingAs($this->student)->postJson(route('commerce.purchase'), $this->checkout($offer))->assertUnprocessable();
        $this->assertDatabaseCount('commerce_orders', 0);
        $this->assertDatabaseCount('commerce_token_entries', 0);
        $this->assertFalse($this->commerce->hasAccess($this->student, $offer));
    }

    public function test_server_ignores_client_supplied_prices(): void
    {
        $offer = $this->offer();
        $this->actingAs($this->student)->post(route('commerce.purchase'), $this->checkout($offer) + ['tokens' => 1, 'amount_vnd' => 1000])->assertRedirect();
        $this->assertSame(49, (int) CommerceOrder::firstOrFail()->tokens);
    }

    public function test_browser_checkout_conflicts_return_to_the_form_without_another_charge(): void
    {
        $offer = $this->offer();
        $this->buy($offer);
        $this->actingAs($this->student)->from(route('commerce.store'))
            ->post(route('commerce.purchase'), $this->checkout($offer) + ['_form' => 'buy-lifetime-'.$offer->id])
            ->assertRedirect(route('commerce.store'))->assertSessionHasErrors('purchase')
            ->assertSessionHasInput('_form', 'buy-lifetime-'.$offer->id);
        $this->assertDatabaseCount('commerce_orders', 1);
        $this->assertSame(1951, (int) $this->student->fresh()->token_balance);
    }

    public function test_paid_pass_is_consumed_only_for_a_successfully_created_attempt_and_resume_is_free(): void
    {
        $offer = $this->offer();
        $order = $this->buy($offer, 'attempt');
        $this->assertSame(20, (int) $order->tokens);
        $this->assertTrue($this->commerce->hasPass($this->student, $offer));
        $start = $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'fresh']);
        $start->assertOk();
        $attempt = UserTest::findOrFail($start->json('user_test_id'));
        $this->assertDatabaseHas('commerce_passes', ['order_id' => $order->id, 'user_test_id' => $attempt->id]);
        $this->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'continue'])->assertOk()->assertJsonPath('user_test_id', $attempt->id);
        $this->post(route('my-practice.resume', $attempt))->assertRedirect();
        $this->assertSame(1980, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_token_entries', 1);
        $this->assertSame(10, $this->commerce->accessState($this->student, $offer)['attempt_tokens']);
        $this->assertSame(35, $this->commerce->accessState($this->student, $offer)['lifetime_tokens']);
    }

    public function test_continue_without_an_existing_attempt_cannot_bypass_purchase(): void
    {
        $offer = $this->offer();
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'continue'])->assertStatus(402);
        $this->assertDatabaseCount('user_tests', 0);
    }

    public function test_a_paid_pass_does_not_allow_section_practice_or_disappear_on_failure(): void
    {
        $offer = $this->offer();
        $this->buy($offer, 'attempt');
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'fresh', 'section_type' => 'math'])->assertStatus(402);
        $this->assertTrue($this->commerce->hasPass($this->student, $offer));
        $this->assertDatabaseCount('user_tests', 0);
        $options = $this->getJson('/engine/test/'.$offer->test_id.'/attempt-options')->assertOk();
        $this->assertArrayNotHasKey('math', $options->json('scopes'));
        $this->assertSame(49, $options->json('commerce.lifetime_tokens'));
    }

    public function test_failed_fresh_start_preserves_old_attempt_and_does_not_consume_another_pass(): void
    {
        $offer = $this->offer();
        $this->buy($offer, 'attempt');
        $response = $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'fresh'])->assertOk();
        $attempt = UserTest::findOrFail($response->json('user_test_id'));
        $this->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'fresh', 'confirm_fresh' => true])->assertStatus(402);
        $this->assertSame('in_progress', $attempt->fresh()->status);
        $this->assertDatabaseCount('user_tests', 1);
    }

    public function test_lifetime_access_allows_sections_and_unlimited_new_attempts(): void
    {
        $offer = $this->offer('Private owned test', false);
        $this->buy($offer);
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, ['section_type' => 'math'])->assertOk();
        $this->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'fresh', 'confirm_fresh' => true])->assertOk();
        $this->assertDatabaseCount('commerce_orders', 1);
        $this->get(route('home.practice'))->assertOk()->assertSee('Private owned test');
    }

    public function test_deletion_does_not_reset_repeat_price_or_upgrade_eligibility(): void
    {
        $offer = $this->offer();
        $this->buy($offer, 'attempt');
        $result = $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
        $attempt = UserTest::findOrFail($result->json('user_test_id'));
        $this->deleteJson(route('my-practice.destroy', $attempt))->assertOk();
        $this->assertSame(10, (int) $this->buy($offer, 'attempt')->tokens);
        $this->assertSame(35, (int) $this->buy($offer)->tokens);
    }

    public function test_cannot_buy_duplicate_lifetime_access_or_another_unused_pass(): void
    {
        $offer = $this->offer();
        $this->buy($offer, 'attempt');
        $this->actingAs($this->student)->postJson(route('commerce.purchase'), array_merge($this->checkout($offer), ['kind' => 'attempt']))->assertStatus(409);
        $this->buy($offer);
        $this->postJson(route('commerce.purchase'), $this->checkout($offer))->assertStatus(409);
        $this->assertDatabaseCount('commerce_orders', 2);
    }

    public function test_free_tag_removal_preserves_current_attempt_but_blocks_new_starts(): void
    {
        $offer = $this->offer();
        $offer->update(['is_free' => true]);
        $result = $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
        $offer->update(['is_free' => false]);
        $this->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'continue'])->assertOk()->assertJsonPath('user_test_id', $result->json('user_test_id'));
        $this->postJson('/engine/test/start/'.$offer->test_id, ['mode' => 'fresh', 'confirm_fresh' => true])->assertStatus(402);
    }

    public function test_dynamic_guest_catalog_has_no_fixed_test_count_or_configured_ulid_dependency(): void
    {
        config(['public_trial.tests' => []]);
        $first = $this->offer('Free test one');
        $second = $this->offer('Free test two');
        $paid = $this->offer('Paid only');
        $first->update(['is_free' => true]);
        $second->update(['is_free' => true]);
        $this->get(route('public-trial.index'))->assertOk()->assertSee('class="public-site"', false)
            ->assertDontSee('product-ui')->assertSee('Free test one')->assertSee('Free test two')->assertDontSee('Paid only');
        $this->post(route('public-trial.start'), ['test_ulid' => $first->test->ulid])->assertRedirect();
        $this->assertDatabaseCount('user_tests', 1);
        $this->assertTrue((bool) UserTest::firstOrFail()->is_public_trial);
        $this->assertDatabaseCount('commerce_orders', 0);
        $this->post(route('public-trial.start'), ['test_ulid' => $paid->test->ulid])->assertRedirect()->assertSessionHas('error');
    }

    public function test_registered_trial_route_cannot_start_a_paid_test_for_free(): void
    {
        $offer = $this->offer();
        $this->actingAs($this->student)->post(route('public-trial.start'), ['test_ulid' => $offer->test->ulid])->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseCount('user_tests', 0);
    }

    public function test_explicit_teacher_sharing_and_admin_preview_remain_available(): void
    {
        $offer = $this->offer();
        $teacher = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved', 'email_verified_at' => now()]);
        $this->assertTrue($this->commerce->bypassesPurchase($this->admin, $offer->test));
        $this->assertFalse($this->commerce->bypassesPurchase($teacher, $offer->test));
        $offer->test->shares()->create(['user_id' => $teacher->id, 'shared_by' => $this->admin->id]);
        $this->assertTrue($this->commerce->bypassesPurchase($teacher, $offer->test));
        $this->actingAs($teacher)->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
        $this->assertDatabaseCount('commerce_orders', 0);
    }

    /** @return array<string, array{bool}> */
    public static function commercialVisibility(): array
    {
        return ['private content' => [false], 'public content' => [true]];
    }

    #[DataProvider('commercialVisibility')]
    public function test_practice_purchase_does_not_grant_content_export_clone_or_reuse(bool $public): void
    {
        $offer = $this->offer('Commercial authoring boundary', $public);
        $section = $offer->test->sections()->firstOrFail();
        $module = $section->modules()->firstOrFail();
        $question = $module->questions->firstOrFail();
        DB::table('sections')->where('test_id', $offer->test_id)->update(['is_public' => $public]);
        DB::table('modules')->whereIn('id', $offer->test->sections->flatMap->modules->pluck('id'))->update(['is_public' => $public]);
        $teacher = User::factory()->teacher()->create();
        $teacher->forceFill(['token_balance' => 100])->save();
        $this->assertTrue(Test::discoverableTo($teacher)->whereKey($offer->test_id)->exists());
        $this->assertFalse(Test::visibleTo($teacher)->whereKey($offer->test_id)->exists());
        $this->actingAs($teacher)->get(route('home.practice'))->assertOk()->assertSee($offer->test->title);
        $this->postJson('/engine/test/start/'.$offer->test_id, [])->assertStatus(402);
        $this->getJson('/admin/tests/'.$offer->test_id.'/export')->assertNotFound();
        $this->getJson('/admin/modules/'.$module->id.'/export')->assertNotFound();
        $this->getJson('/admin/questions/'.$question->id)->assertNotFound();
        $this->postJson('/admin/tests/'.$offer->test_id.'/clone')->assertNotFound();
        $this->postJson('/admin/sections/'.$section->id.'/derive-test', ['title' => 'Forbidden copy'])->assertForbidden();

        $this->commerce->purchase($teacher, $this->checkout($offer));
        $this->assertTrue($this->commerce->hasAccess($teacher, $offer));
        $this->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
        $this->getJson('/admin/modules/'.$module->id.'/export')->assertNotFound();
        $this->postJson('/admin/tests/'.$offer->test_id.'/clone')->assertNotFound();

        $offer->test->shares()->create(['user_id' => $teacher->id, 'shared_by' => $this->admin->id]);
        $this->getJson('/admin/modules/'.$module->id.'/export')->assertOk()->assertSee('correct_choice');
        $this->postJson('/admin/tests/'.$offer->test_id.'/clone')->assertCreated();
    }

    /** @return array<string, array{string}> */
    public static function retainedPurchaseKinds(): array
    {
        return ['lifetime ownership' => ['lifetime'], 'unused practice pass' => ['attempt']];
    }

    #[DataProvider('retainedPurchaseKinds')]
    public function test_sold_legacy_content_is_immutable_before_the_first_attempt(string $kind): void
    {
        $offer = $this->offer();
        $this->buy($offer, $kind);
        $section = $offer->test->sections()->firstOrFail();
        $module = $section->modules()->firstOrFail();
        $question = $module->questions->firstOrFail();
        $this->assertDatabaseCount('user_tests', 0);
        $this->actingAs($this->admin)->deleteJson('/admin/sections/'.$section->id)->assertUnprocessable();
        $this->deleteJson('/admin/modules/'.$module->id)->assertUnprocessable();
        $this->putJson('/admin/sections/'.$section->id, ['name' => 'Changed'])->assertUnprocessable();
        $this->patchJson('/admin/modules/'.$module->id, ['duration_minutes' => 1])->assertUnprocessable();
        $this->putJson('/admin/modules/'.$module->id.'/reorder-questions', ['question_ids' => [$question->id]])->assertUnprocessable();
        $this->putJson('/admin/questions/'.$question->id, [
            'stem' => 'Changed paid question', 'question_type' => Question::TYPE_MCQ,
            'choices' => array_map(fn ($label) => ['label' => $label, 'content' => $label], ['A', 'B', 'C', 'D']),
            'correct_choice' => 'B',
        ])->assertUnprocessable()->assertJsonPath('message', 'Published or commercial questions cannot be edited directly.');
        $this->postJson('/admin/questions/batch-update', ['question_ids' => [$question->id], 'difficulty' => 'hard'])
            ->assertUnprocessable()->assertJsonPath('message', "Question #{$question->id} belongs to immutable published or commercial content.");
        $this->deleteJson('/admin/questions/'.$question->id)->assertUnprocessable();
        $this->putJson('/admin/tests/'.$offer->test_id, ['test_type' => 'module_only'])->assertUnprocessable();
        $originalPassage = $question->passage;
        $editable = $question->replicate();
        $editable->save();
        $this->putJson('/admin/questions/'.$editable->id, [
            'stem' => 'Editable pool question', 'question_type' => Question::TYPE_MCQ,
            'choices' => array_map(fn ($label) => ['label' => $label, 'content' => $label], ['A', 'B', 'C', 'D']),
            'correct_choice' => 'B', 'passage_content' => 'Changed pool passage',
        ])->assertOk();
        $this->assertSame($originalPassage->content, $originalPassage->fresh()->content);
        $this->assertNotSame($originalPassage->id, $editable->fresh()->passage_id);
        foreach ([fn () => app(TestManagementService::class)->deleteSection($section->id, true),
            fn () => app(TestManagementService::class)->deleteModule($module->id, true)] as $delete) {
            try {
                $delete();
                $this->fail('Commercial content deletion must fail at the service boundary.');
            } catch (ValidationException) {
                $this->assertFalse($section->fresh()->trashed());
                $this->assertFalse($module->fresh()->trashed());
            }
        }
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
        $this->assertDatabaseCount('commerce_orders', 1);
    }

    public function test_commercial_family_draft_remains_editable_after_a_snapshot_is_published(): void
    {
        $offer = $this->offer();
        $this->buy($offer);
        $publishedId = $this->actingAs($this->admin)->putJson('/admin/tests/'.$offer->test_id, ['republish' => true])
            ->assertOk()->json('data.id');
        $published = Test::findOrFail($publishedId);
        $draft = $offer->test->fresh();
        $this->assertTrue($published->hasImmutableContent());
        $this->assertFalse($draft->hasImmutableContent());
        $draftSection = $draft->sections()->firstOrFail();
        $this->actingAs($this->admin)->putJson('/admin/sections/'.$draftSection->id, ['name' => 'Revised draft section'])->assertOk();
        $this->assertNotSame('Revised draft section', $published->sections()->firstOrFail()->name);
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$published->id, [])->assertOk();
    }

    public function test_order_and_wallet_access_is_owner_only_and_admin_forms_are_protected(): void
    {
        $order = $this->buy($this->offer());
        $other = User::factory()->create(['role' => 'student', 'email_verified_at' => now()]);
        $this->actingAs($other)->get(route('commerce.orders.show', $order->ulid))->assertNotFound();
        $this->get(route('commerce.admin'))->assertForbidden();
        $this->post(route('commerce.adjust'), ['user_id' => $other->id, 'tokens' => 100, 'reason' => 'Forged'])->assertForbidden();
    }

    public function test_disabled_commerce_preserves_legacy_practice_and_hides_store(): void
    {
        $offer = $this->offer();
        config(['commerce.enabled' => false]);
        $this->get(route('commerce.store'))->assertNotFound();
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
    }

    public function test_store_wallet_order_and_admin_surfaces_render_with_real_purchases(): void
    {
        $offer = $this->offer('Published SAT offer');
        $this->get(route('commerce.store'))->assertOk()->assertSee('Published SAT offer')->assertSeeText('49 tokens');
        $order = $this->buy($offer);
        $this->actingAs($this->student)->get(route('commerce.wallet'))->assertOk()->assertSee('Published SAT offer')->assertSee('Lifetime access');
        $this->get(route('commerce.orders.show', $order->ulid))->assertOk()->assertSee('Payment complete');
        $this->getJson(route('commerce.orders.show', $order->ulid))->assertOk()->assertJsonPath('fulfilled', true);
        $this->actingAs($this->admin)->get(route('commerce.admin'))->assertOk()->assertSee('Commerce overview');
    }

    public function test_admin_can_change_prices_and_free_tags_without_changing_old_orders(): void
    {
        $offer = $this->offer();
        $order = $this->buy($offer);
        $this->actingAs($this->admin)->post(route('commerce.offers.save'), ['test_id' => $offer->test_id, 'listed' => 1, 'is_free' => 1, 'lifetime_tokens' => 60, 'first_attempt_tokens' => 25, 'retake_tokens' => 12, 'upgrade_discount_percent' => 25])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($offer->fresh()->is_free);
        $this->assertSame(49, (int) $order->fresh()->tokens);
        $this->assertTrue($this->commerce->hasAccess($this->student, $offer));
    }

    public function test_commercial_content_cannot_be_archived_or_deleted(): void
    {
        $offer = $this->offer();
        $this->expectException(ValidationException::class);
        $offer->test->delete();
    }

    public function test_commercial_content_can_be_unlisted_without_revoking_ownership(): void
    {
        $offer = $this->offer('Retained private test', false);
        $this->buy($offer);
        $offer->update(['listed' => false]);
        $this->get(route('commerce.store'))->assertOk()->assertDontSee('Retained private test');
        $this->actingAs($this->student)->get(route('home.practice'))->assertOk()->assertSee('Retained private test');
    }

    public function test_ownership_and_an_issued_attempt_survive_publication_of_a_corrected_version(): void
    {
        $offer = $this->offer('Versioned private test', false);
        $this->buy($offer);
        $start = $this->actingAs($this->student)->postJson('/engine/test/start/'.$offer->test_id, [])->assertOk();
        $attempt = UserTest::findOrFail($start->json('user_test_id'));
        $published = app(TestManagementService::class)->publishTest($offer->test, $this->admin);
        $this->assertSame($offer->id, CommerceOffer::forTest($published)?->id);
        $this->assertSame($published->id, $offer->fresh()->currentTest()?->id);
        $this->assertTrue($this->commerce->hasAccess($this->student, $offer));
        $this->getJson('/engine/test/'.$offer->test_id.'/attempt-options')->assertOk()->assertJsonPath('can_start_fresh', false);
        $this->get(route('engine.session', ['ulid' => $attempt->currentModule->ulid, 'attempt' => $attempt->ulid]))->assertOk();
        $this->postJson('/engine/test/start/'.$published->id, ['mode' => 'fresh', 'confirm_fresh' => true])->assertOk();
        $this->assertDatabaseCount('commerce_orders', 1);
        $this->assertSame($offer->test_id, $attempt->fresh()->test_id);
    }

    public function test_manual_adjustments_are_audited_and_cannot_overdraw(): void
    {
        $this->actingAs($this->admin)->post(route('commerce.adjust'), ['user_id' => $this->student->id, 'tokens' => 50, 'reason' => 'Agreed correction'])->assertRedirect();
        $this->assertSame(2050, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseHas('commerce_token_entries', ['actor_id' => $this->admin->id, 'tokens' => 50, 'reason' => 'Agreed correction']);
        $this->postJson(route('commerce.adjust'), ['user_id' => $this->student->id, 'tokens' => -3000, 'reason' => 'Invalid correction'])->assertUnprocessable();
        $this->assertDatabaseCount('commerce_token_entries', 1);
    }

    public function test_tutor_requests_are_validated_and_can_be_managed_by_admin(): void
    {
        $this->actingAs($this->student)->post(route('commerce.tutor'), ['contact' => 'parent@example.test', 'message' => 'Help with SAT math'])->assertRedirect();
        $id = DB::table('commerce_tutor_requests')->value('id');
        $this->actingAs($this->admin)->patch(route('commerce.tutors.update', $id), ['status' => 'contacted'])->assertRedirect();
        $this->assertDatabaseHas('commerce_tutor_requests', ['id' => $id, 'status' => 'contacted']);
    }

    /** @return array<string, array{int}> */
    public static function invalidTopups(): array
    {
        return ['below minimum' => [10000], 'wrong multiple' => [25000], 'negative' => [-20000], 'above maximum' => [10010000]];
    }

    #[DataProvider('invalidTopups')]
    public function test_topup_amount_rules_are_enforced_on_server(int $amount): void
    {
        $this->actingAs($this->student)->postJson(route('commerce.purchase'), ['kind' => 'topup', 'method' => 'payos', 'amount_vnd' => $amount, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('commerce_orders', 0);
    }

    public function test_real_payments_are_disabled_until_configured(): void
    {
        $this->actingAs($this->student)->postJson(route('commerce.purchase'), ['kind' => 'topup', 'method' => 'payos', 'amount_vnd' => 50000, 'idempotency_key' => (string) Str::uuid()])->assertStatus(503);
        $this->assertDatabaseCount('commerce_orders', 0);
    }

    /** @param array<string, mixed> $overrides */
    private function pending(string $kind = 'topup', array $overrides = []): CommerceOrder
    {
        return CommerceOrder::create(array_merge(['ulid' => (string) Str::ulid(), 'user_id' => $this->student->id, 'kind' => $kind, 'method' => 'payos', 'status' => 'pending', 'tokens' => 50, 'amount_vnd' => 50000, 'idempotency_key' => (string) Str::uuid(), 'snapshot' => ['title' => 'Test payment']], $overrides));
    }

    public function test_dashboard_separates_cash_checkouts_from_token_spending_and_uses_completion_dates(): void
    {
        $this->pending(overrides: ['status' => 'paid', 'tokens' => 100, 'amount_vnd' => 100000, 'created_at' => '2026-09-01 12:00:00', 'fulfilled_at' => now()]);
        $this->pending('lifetime', ['method' => 'tokens', 'status' => 'paid', 'tokens' => 49, 'amount_vnd' => 49000, 'fulfilled_at' => now()]);
        $this->pending('attempt', ['status' => 'paid', 'tokens' => 20, 'amount_vnd' => 20000, 'fulfilled_at' => now()]);
        $this->pending(overrides: ['status' => 'paid', 'fulfilled_at' => '2026-11-15 23:59:59']);
        $this->pending(overrides: ['status' => 'review', 'amount_vnd' => 999000]);
        $this->pending(overrides: ['status' => 'refunded', 'amount_vnd' => 999000]);
        $this->pending(overrides: ['status' => 'paid', 'fulfilled_at' => null, 'amount_vnd' => 999000]);
        $response = $this->actingAs($this->admin)->get(route('commerce.admin'))->assertOk();
        $response->assertViewHas('current', ['payments' => 120000, 'purchases' => 2, 'spent' => 49, 'topups' => 100, 'leads' => 0])
            ->assertViewHas('previous', ['payments' => 50000, 'purchases' => 0, 'spent' => 0, 'topups' => 50, 'leads' => 0]);
        $this->assertSame(30, count($response->viewData('trend')));
        $this->assertSame(120000, array_sum(array_column($response->viewData('trend'), 'value')));
        $this->assertSame(2000, (int) $this->student->fresh()->token_balance);
    }

    public function test_dashboard_custom_dates_include_full_days_and_validate_invalid_ranges(): void
    {
        foreach (['2026-11-30 23:59:59' => 10000, '2026-12-01 00:00:00' => 30000, '2026-12-02 23:59:59' => 40000, '2026-12-03 00:00:00' => 50000] as $date => $amount) {
            $this->pending(overrides: ['status' => 'paid', 'fulfilled_at' => $date, 'amount_vnd' => $amount, 'tokens' => $amount / 1000]);
        }
        $selection = ['period' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-02'];
        $response = $this->actingAs($this->admin)->get(route('commerce.admin', $selection))->assertOk();
        $this->assertSame(70000, $response->viewData('current')['payments']);
        $this->assertSame(10000, $response->viewData('previous')['payments']);
        $this->assertCount(2, $response->viewData('trend'));
        $this->getJson(route('commerce.admin', ['period' => 'custom', 'from' => '2025-01-01', 'to' => '2026-12-15']))->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson(route('commerce.admin', ['period' => 'custom', 'from' => '2026-12-02', 'to' => '2026-12-01']))->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(route('commerce.admin', ['section' => 'orders', 'status' => 'invented']))->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_dashboard_live_queues_retain_old_obligations_and_expired_plan_deliveries(): void
    {
        $this->pending(overrides: ['status' => 'review', 'created_at' => '2026-08-01 12:00:00']);
        $this->pending(overrides: ['created_at' => '2026-08-02 12:00:00']);
        $plan = CommercePlan::where('months', 3)->firstOrFail();
        $expiredOrder = $this->pending('plan', ['status' => 'paid', 'fulfilled_at' => '2026-07-01 12:00:00']);
        $expired = DB::table('commerce_enrollments')->insertGetId(['user_id' => $this->student->id, 'plan_id' => $plan->id, 'order_id' => $expiredOrder->id, 'starts_at' => '2026-07-01 12:00:00', 'ends_at' => '2026-10-01 12:00:00']);
        $activeOrder = $this->pending('plan', ['status' => 'paid', 'fulfilled_at' => now()]);
        DB::table('commerce_enrollments')->insert(['user_id' => $this->student->id, 'plan_id' => $plan->id, 'order_id' => $activeOrder->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        foreach ([['2026-09-01 12:00:00', null, 'Missing stock'], ['2026-12-18 12:00:00', null, null], ['2026-08-01 12:00:00', '2026-08-01 12:00:00', null]] as $period => [$due, $delivered, $error]) {
            DB::table('commerce_deliveries')->insert(['enrollment_id' => $expired, 'period' => $period, 'due_at' => $due, 'quantity' => 2, 'delivered_at' => $delivered, 'error' => $error]);
        }
        DB::table('commerce_tutor_requests')->insert(['user_id' => $this->student->id, 'contact' => 'parent@example.test', 'message' => 'Tutor support', 'status' => 'new', 'created_at' => '2026-08-01 12:00:00']);
        $response = $this->actingAs($this->admin)->get(route('commerce.admin', ['period' => 'today']))->assertOk();
        $response->assertViewHas('attention', ['review' => 1, 'pending' => 1, 'due' => 1, 'blocked' => 1, 'tutors' => 1])->assertViewHas('activePlans', 1);
        $this->assertSame(0, $response->viewData('current')['leads']);
        $this->get(route('commerce.admin', ['section' => 'releases', 'delivery' => 'blocked']))->assertOk()->assertSeeText('Missing stock');
        $this->get(route('commerce.admin', ['section' => 'releases', 'delivery' => 'scheduled']))->assertOk()->assertViewHas('deliveries', fn ($rows) => $rows->total() === 1);
        $this->get(route('commerce.admin', ['section' => 'plans', 'enrollment' => 'ended']))->assertOk()->assertViewHas('enrollments', fn ($rows) => $rows->total() === 1);
        $this->get(route('commerce.admin', ['section' => 'tutors', 'period' => 'all', 'tutor_status' => 'new']))->assertOk()->assertSeeText('parent@example.test');
    }

    public function test_dashboard_order_filters_and_pagination_preserve_the_selected_date_basis(): void
    {
        $target = $this->pending('lifetime', ['method' => 'tokens', 'status' => 'paid', 'fulfilled_at' => now(), 'created_at' => '2026-09-01 12:00:00']);
        $this->pending('lifetime', ['status' => 'paid', 'fulfilled_at' => now()]);
        $filters = ['section' => 'orders', 'period' => 'today', 'basis' => 'completed', 'status' => 'paid', 'method' => 'tokens', 'kind' => 'product', 'q' => $this->student->email];
        $this->actingAs($this->admin)->get(route('commerce.admin', $filters))->assertOk()->assertViewHas('orders', fn ($rows) => $rows->pluck('id')->all() === [$target->id]);
        $this->get(route('commerce.admin', array_replace($filters, ['basis' => 'created'])))->assertOk()->assertViewHas('orders', fn ($rows) => $rows->isEmpty());
        for ($i = 0; $i < 21; $i++) {
            $this->pending('attempt', ['method' => 'tokens', 'status' => 'paid', 'fulfilled_at' => now()]);
        }
        $response = $this->get(route('commerce.admin', $filters))->assertOk();
        $this->assertSame(22, $response->viewData('orders')->total());
        $this->assertStringContainsString('basis=completed', $response->viewData('orders')->nextPageUrl());
        $this->assertStringContainsString('method=tokens', $response->viewData('orders')->nextPageUrl());
        $this->get($response->viewData('orders')->nextPageUrl())->assertOk()->assertViewHas('orders', fn ($rows) => $rows->count() === 2);
        $this->get(route('commerce.orders.show', $target->ulid))->assertOk()->assertSeeText('Back to commerce orders');
    }

    public function test_dashboard_sections_render_without_loading_unrelated_editors(): void
    {
        $this->actingAs($this->admin)->get(route('commerce.admin'))->assertOk()->assertSeeText('Business overview')->assertDontSeeText('Manual token adjustment');
        foreach (['offers' => 'Add a test offer', 'plans' => 'Monthly plan settings', 'releases' => 'Prepare a monthly release', 'tokens' => 'Manual token adjustment', 'tutors' => 'Tutor requests'] as $section => $heading) {
            $this->get(route('commerce.admin', ['section' => $section]))->assertOk()->assertSeeText($heading)->assertDontSeeText('Business overview');
        }
    }

    public function test_verified_payment_is_idempotent_and_credits_exact_integer_tokens(): void
    {
        $order = $this->pending();
        $this->commerce->confirmPayment($order->id, 50000, 'bank-transfer-1');
        $this->commerce->confirmPayment($order->id, 50000, 'bank-transfer-1');
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(2050, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_token_entries', 1);
    }

    public function test_mismatched_and_reused_bank_transfers_never_grant_tokens(): void
    {
        $first = $this->pending();
        $this->commerce->confirmPayment($first->id, 50000, 'same-bank-transfer');
        $second = $this->pending();
        $this->commerce->confirmPayment($second->id, 50000, 'same-bank-transfer');
        $third = $this->pending();
        $this->commerce->confirmPayment($third->id, 49999, 'other-transfer');
        $this->assertSame('review', $second->fresh()->status);
        $this->assertSame('review', $third->fresh()->status);
        $this->assertSame(2050, (int) $this->student->fresh()->token_balance);
    }

    public function test_failed_or_refunded_checkout_cannot_be_silently_fulfilled(): void
    {
        $failed = $this->pending(overrides: ['status' => 'failed']);
        $this->commerce->confirmPayment($failed->id, 50000, 'late-payment');
        $this->assertSame('review', $failed->fresh()->status);
        $refunded = $this->pending(overrides: ['status' => 'refunded']);
        $this->commerce->confirmPayment($refunded->id, 50000, 'refunded-payment');
        $this->assertSame('refunded', $refunded->fresh()->status);
        $this->assertDatabaseCount('commerce_token_entries', 0);
    }

    public function test_direct_purchase_fulfillment_and_price_snapshots_survive_price_changes(): void
    {
        $offer = $this->offer();
        $order = $this->pending('lifetime', ['offer_id' => $offer->id, 'tokens' => 49, 'amount_vnd' => 49000]);
        $offer->update(['lifetime_tokens' => 80]);
        $this->commerce->confirmPayment($order->id, 49000, 'direct-lifetime');
        $this->assertTrue($this->commerce->hasAccess($this->student, $offer));
        $this->assertSame(2000, (int) $this->student->fresh()->token_balance);
    }

    public function test_duplicate_direct_ownership_moves_payment_to_review_without_double_grant(): void
    {
        $offer = $this->offer();
        $this->buy($offer);
        $order = $this->pending('lifetime', ['offer_id' => $offer->id, 'tokens' => 49, 'amount_vnd' => 49000]);
        $this->commerce->confirmPayment($order->id, 49000, 'needs-refund');
        $this->assertSame('review', $order->fresh()->status);
        $this->assertDatabaseCount('commerce_accesses', 1);
    }

    public function test_unsigned_webhook_is_rejected_and_return_url_cannot_mark_paid(): void
    {
        config(['commerce.payments_enabled' => true, 'commerce.payos.client_id' => 'client', 'commerce.payos.api_key' => 'key', 'commerce.payos.checksum_key' => 'checksum']);
        $order = $this->pending();
        $this->postJson(route('commerce.webhook'), ['data' => ['orderCode' => $order->id, 'amount' => 50000], 'signature' => 'fake'])->assertStatus(400);
        $this->actingAs($this->student)->get(route('commerce.orders.show', $order->ulid).'?status=PAID&success=true')->assertOk();
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_signed_payos_webhook_uses_official_verifier_and_replay_does_not_credit_twice(): void
    {
        config(['commerce.payments_enabled' => true, 'commerce.payos.client_id' => 'client', 'commerce.payos.api_key' => 'key', 'commerce.payos.checksum_key' => 'checksum']);
        $order = $this->pending();
        $data = ['orderCode' => $order->id, 'amount' => 50000, 'description' => 'SAT payment', 'accountNumber' => '123456789', 'reference' => 'signed-bank-transfer', 'transactionDateTime' => '2026-12-15 12:00:00', 'currency' => 'VND', 'paymentLinkId' => 'payment-link', 'code' => '00', 'desc' => 'success'];
        ksort($data);
        $signature = hash_hmac('sha256', implode('&', array_map(fn ($key) => $key.'='.$data[$key], array_keys($data))), 'checksum');
        $payload = ['code' => '00', 'desc' => 'success', 'success' => true, 'data' => $data, 'signature' => $signature];
        $this->postJson(route('commerce.webhook'), $payload)->assertOk();
        $this->postJson(route('commerce.webhook'), $payload)->assertOk();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(2050, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_token_entries', 1);
        $payload['data']['amount'] = 100000;
        $this->postJson(route('commerce.webhook'), $payload)->assertStatus(400);
    }

    private function mockPaymentRequests(): PaymentRequests&MockObject
    {
        config(['commerce.payments_enabled' => true, 'commerce.payos.client_id' => 'client', 'commerce.payos.api_key' => 'key', 'commerce.payos.checksum_key' => 'checksum']);
        $sdk = $this->createMock(PayOS::class);
        $requests = $this->createMock(PaymentRequests::class);
        $sdk->paymentRequests = $requests;
        $service = $this->getMockBuilder(CommerceService::class)->onlyMethods(['payos'])->getMock();
        $service->method('payos')->willReturn($sdk);
        $this->commerce = $service;
        $this->app->instance(CommerceService::class, $service);

        return $requests;
    }

    public function test_direct_checkout_uses_exact_server_price_and_stable_order_code(): void
    {
        $offer = $this->offer();
        $requests = $this->mockPaymentRequests();
        $requests->expects($this->once())->method('create')->with($this->callback(function (array $input): bool {
            $this->assertSame(49000, $input['amount']);
            $this->assertIsInt($input['orderCode']);
            $this->assertStringContainsString('/orders/', $input['returnUrl']);

            return true;
        }))->willReturn(new CreatePaymentLinkResponse('970422', '123456789', 'Center', 49000, 'SAT', 1, 'VND', 'link', PaymentLinkStatus::PENDING, 'https://pay.payos.vn/web/link', 'qr'));
        $order = $this->buy($offer, overrides: ['method' => 'payos']);
        $this->assertSame('https://pay.payos.vn/web/link', $order->checkout_url);
        $this->assertSame('pending', $order->status);
        $this->assertFalse($this->commerce->hasAccess($this->student, $offer));
        $this->assertDatabaseCount('commerce_token_entries', 0);
    }

    public function test_missed_webhook_is_recovered_by_verified_provider_reconciliation(): void
    {
        $requests = $this->mockPaymentRequests();
        $order = $this->pending();
        $requests->expects($this->once())->method('get')->with($order->id)->willReturn(new PaymentLink('link', $order->id, 50000, 50000, 0, PaymentLinkStatus::PAID, now()->toIso8601String(), []));
        $this->actingAs($this->student)->post(route('commerce.orders.check', $order->ulid))->assertRedirect()->assertSessionHas('success');
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(2050, (int) $this->student->fresh()->token_balance);
    }

    public function test_partial_payment_is_reviewed_and_cancelled_payment_is_not_fulfilled(): void
    {
        $requests = $this->mockPaymentRequests();
        $partial = $this->pending();
        $cancelled = $this->pending();
        $requests->method('get')->willReturnCallback(fn ($id) => (int) $id === (int) $partial->id
            ? new PaymentLink('partial', $partial->id, 50000, 10000, 40000, PaymentLinkStatus::UNDERPAID, now()->toIso8601String(), [])
            : new PaymentLink('cancelled', $cancelled->id, 50000, 0, 50000, PaymentLinkStatus::CANCELLED, now()->toIso8601String(), []));
        $this->commerce->reconcile($partial);
        $this->commerce->reconcile($cancelled);
        $this->assertSame('review', $partial->fresh()->status);
        $this->assertSame('failed', $cancelled->fresh()->status);
        $this->assertDatabaseCount('commerce_token_entries', 0);
    }

    public function test_provider_timeout_keeps_the_order_pending_without_granting_access(): void
    {
        $offer = $this->offer();
        $requests = $this->mockPaymentRequests();
        $requests->expects($this->once())->method('create')->willThrowException(new \RuntimeException('Network unavailable'));
        $order = $this->buy($offer, overrides: ['method' => 'payos']);
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->checkout_url);
        $this->assertFalse($this->commerce->hasAccess($this->student, $offer));
    }

    public function test_stale_reconciliation_cannot_overwrite_a_concurrently_confirmed_payment(): void
    {
        $requests = $this->mockPaymentRequests();
        $order = $this->pending();
        $requests->expects($this->once())->method('get')->willReturnCallback(function () use ($order): PaymentLink {
            $this->commerce->confirmPayment((int) $order->id, 50000, 'concurrent-bank-reference');

            return new PaymentLink('expired', $order->id, 50000, 0, 50000, PaymentLinkStatus::EXPIRED, now()->toIso8601String(), []);
        });
        $this->commerce->reconcile($order);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(2050, (int) $this->student->fresh()->token_balance);
        $this->assertDatabaseCount('commerce_token_entries', 1);
    }

    public function test_admin_can_update_plan_release_and_record_review_resolution(): void
    {
        $offers = $this->release('2026-12', 3);
        $plan = CommercePlan::where('months', 3)->firstOrFail();
        $this->actingAs($this->admin)->put(route('commerce.plans.save', $plan), ['name' => 'New plan name', 'price_tokens' => 300, 'listed' => 1])->assertRedirect();
        $this->post(route('commerce.releases.save'), ['month' => '2027-01', 'offer_ids' => [$offers[0]->id, $offers[1]->id], 'replacement_offer_ids' => [$offers[2]->id], 'published' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('commerce_releases', ['month' => '2027-01', 'published' => true]);
        $order = $this->pending(overrides: ['status' => 'review']);
        $this->post(route('commerce.orders.resolve', $order->ulid), ['action' => 'retry', 'reason' => 'Stock replenished'])->assertRedirect();
        $this->assertSame('pending', $order->fresh()->status);
        $this->post(route('commerce.orders.resolve', $order->ulid), ['action' => 'refunded', 'reason' => 'Bank refund completed'])->assertRedirect();
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertDatabaseCount('commerce_token_entries', 0);
    }

    public function test_listing_requires_explanations_and_published_content_quality(): void
    {
        $offer = $this->offer();
        $firstQuestionId = $offer->test->sections()->with('modules.questions')->get()->sortBy('order')->first()->modules->first()->questions->first()->id;
        DB::table('question_explanations')->delete();

        $response = $this->actingAs($this->admin)
            ->from(route('commerce.admin', ['section' => 'offers']))
            ->post(route('commerce.offers.save'), [
                'test_id' => $offer->test_id,
                'listed' => 1,
                'lifetime_tokens' => 49,
                'first_attempt_tokens' => 20,
                'retake_tokens' => 10,
                'upgrade_discount_percent' => 30,
            ]);

        $response->assertRedirect(route('commerce.admin', ['section' => 'offers']))
            ->assertSessionHasErrors('test_structure');

        $message = session('errors')->first('test_structure');
        $this->assertStringContainsString("Question #{$firstQuestionId}", $message);

        $links = session('commerce_error_links');
        $this->assertIsArray($links);
        $this->assertCount(1, $links);
        $this->assertSame("Edit Question #{$firstQuestionId}", $links[0]['label']);
        $this->assertStringContainsString("edit_question={$firstQuestionId}", $links[0]['href']);
        $this->assertStringContainsString('focus=explanation', $links[0]['href']);
    }

    public function test_listing_published_snapshot_reports_canonical_question_id_and_quick_navigate_links(): void
    {
        $draft = ScoringFormBuilder::normalFull('Official Mock Test Nov');
        $draft->forceFill(['created_by' => $this->admin->id, 'is_public' => true])->save();
        $ids = $draft->sections()->with('modules.questions')->get()->flatMap->modules->flatMap->questions->pluck('id')->unique();
        $passage = Passage::create(['content' => 'A short source passage for the Reading and Writing fixture.']);
        DB::table('questions')->whereIn('id', $ids)->update(['is_complete' => true, 'skill_domain' => 'algebra']);
        DB::table('questions')->whereIn('id', $ids)->where('section_type', 'reading_writing')->update(['passage_id' => $passage->id, 'skill_domain' => 'craft_and_structure']);
        DB::table('question_explanations')->insert($ids->map(fn ($id) => ['question_id' => $id, 'explanation' => 'Worked explanation.', 'created_at' => now(), 'updated_at' => now()])->all());

        $published = app(TestManagementService::class)->publishTest($draft, $this->admin);
        $snapshotQuestion = $published->sections()->with('modules.questions')->get()->sortBy('order')->first()->modules->sortBy('module_number')->first()->questions->first();
        $canonicalId = (int) $snapshotQuestion->canonical_question_id;
        $this->assertNotSame($canonicalId, (int) $snapshotQuestion->id);

        // Remove explanation from BOTH snapshot and draft canonical question
        DB::table('question_explanations')->whereIn('question_id', [$snapshotQuestion->id, $canonicalId])->delete();

        $response = $this->actingAs($this->admin)
            ->from(route('commerce.admin', ['section' => 'offers']))
            ->post(route('commerce.offers.save'), [
                'test_id' => $published->id,
                'listed' => 1,
                'lifetime_tokens' => 49,
                'first_attempt_tokens' => 20,
                'retake_tokens' => 10,
                'upgrade_discount_percent' => 30,
            ]);

        $response->assertRedirect(route('commerce.admin', ['section' => 'offers']))
            ->assertSessionHasErrors('test_structure');

        $message = session('errors')->first('test_structure');
        $this->assertStringContainsString("Question #{$canonicalId}", $message);
        $this->assertStringNotContainsString("#{$snapshotQuestion->id}", $message);
        $this->assertStringContainsString('Reading & Writing · Module 1 · Q1', $message);

        $links = session('commerce_error_links');
        $this->assertCount(2, $links);
        $this->assertSame("Edit Question #{$canonicalId}", $links[0]['label']);
        $this->assertStringContainsString("edit_question={$canonicalId}", $links[0]['href']);
        $this->assertStringContainsString('focus=explanation', $links[0]['href']);
        $this->assertStringEndsWith('#questions', $links[0]['href']);
        $this->assertSame('Open test to republish', $links[1]['label']);
        $this->assertStringContainsString('test_search=Official%20Mock%20Test%20Nov', $links[1]['href']);
        $this->assertStringEndsWith('#tests', $links[1]['href']);

        $page = $this->actingAs($this->admin)
            ->get(route('commerce.admin', ['section' => 'offers']))
            ->assertOk();
        $page->assertSee('commerce-notice__actions', false);
        $page->assertSee("Edit Question #{$canonicalId}");
        $page->assertSee('Open test to republish');
    }

    public function test_listing_published_snapshot_warns_to_republish_when_draft_already_has_explanation(): void
    {
        $draft = ScoringFormBuilder::normalFull('Draft Ready Test');
        $draft->forceFill(['created_by' => $this->admin->id, 'is_public' => true])->save();
        $ids = $draft->sections()->with('modules.questions')->get()->flatMap->modules->flatMap->questions->pluck('id')->unique();
        $passage = Passage::create(['content' => 'A short source passage for the Reading and Writing fixture.']);
        DB::table('questions')->whereIn('id', $ids)->update(['is_complete' => true, 'skill_domain' => 'algebra']);
        DB::table('questions')->whereIn('id', $ids)->where('section_type', 'reading_writing')->update(['passage_id' => $passage->id, 'skill_domain' => 'craft_and_structure']);
        DB::table('question_explanations')->insert($ids->map(fn ($id) => ['question_id' => $id, 'explanation' => 'Worked explanation.', 'created_at' => now(), 'updated_at' => now()])->all());

        $published = app(TestManagementService::class)->publishTest($draft, $this->admin);
        $snapshotQuestion = $published->sections()->with('modules.questions')->get()->sortBy('order')->first()->modules->sortBy('module_number')->first()->questions->first();
        $canonicalId = (int) $snapshotQuestion->canonical_question_id;

        // Only remove explanation from snapshot; draft still has its explanation
        DB::table('question_explanations')->where('question_id', $snapshotQuestion->id)->delete();

        $this->actingAs($this->admin)
            ->from(route('commerce.admin', ['section' => 'offers']))
            ->post(route('commerce.offers.save'), [
                'test_id' => $published->id,
                'listed' => 1,
                'lifetime_tokens' => 49,
                'first_attempt_tokens' => 20,
                'retake_tokens' => 10,
                'upgrade_discount_percent' => 30,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('test_structure');

        $message = session('errors')->first('test_structure');
        $this->assertStringContainsString("Published version of Question #{$canonicalId}", $message);
        $this->assertStringContainsString('draft already has one', $message);

        $links = session('commerce_error_links');
        $this->assertCount(2, $links);
        $this->assertSame('Open test to republish', $links[0]['label']);
        $this->assertSame("Edit Question #{$canonicalId}", $links[1]['label']);
    }

    public function test_question_bank_search_supports_hash_prefixed_id(): void
    {
        $offer = $this->offer();
        $question = $offer->test->sections()->with('modules.questions')->firstOrFail()->modules->first()->questions->first();

        $this->actingAs($this->admin)
            ->getJson(route('home-dashboard.questions.list', ['q' => '#'.$question->id]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $question->id);
    }

    /** @return list<CommerceOffer> */
    private function release(string $month, int $count = 2): array
    {
        $offers = [];
        for ($i = 0; $i < $count; $i++) {
            $offers[] = $this->offer($month.' release test '.$i);
        }
        CommerceRelease::create(['month' => $month, 'offer_ids' => array_map(fn (CommerceOffer $offer) => $offer->id, array_slice($offers, 0, 2)), 'replacement_offer_ids' => array_map(fn (CommerceOffer $offer) => $offer->id, array_slice($offers, 2)), 'published' => true]);

        return $offers;
    }

    private function buyPlan(int $months = 3): CommerceOrder
    {
        $plan = CommercePlan::where('months', $months)->firstOrFail();
        $plan->update(['listed' => true]);

        return $this->commerce->purchase($this->student, ['kind' => 'plan', 'method' => 'tokens', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()]);
    }

    public function test_three_month_plan_delivers_two_immediately_then_four_on_schedule(): void
    {
        $this->release('2026-12');
        $order = $this->buyPlan();
        $this->assertSame(249, (int) $order->tokens);
        $this->assertDatabaseCount('commerce_deliveries', 3);
        $this->assertDatabaseCount('commerce_accesses', 2);
        $this->release('2027-01');
        $this->release('2027-02');
        $this->travelTo(now()->setDate(2027, 2, 15)->addMinute());
        $this->artisan('commerce:process')->assertSuccessful();
        $this->artisan('commerce:process')->assertSuccessful();
        $this->assertDatabaseCount('commerce_accesses', 6);
        $this->assertSame(3, DB::table('commerce_deliveries')->whereNotNull('delivered_at')->count());
        $this->assertDatabaseCount('commerce_token_entries', 1);
    }

    public function test_six_month_plan_has_six_releases_and_keeps_original_day_after_short_months(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 31));
        $this->release('2027-01');
        $order = $this->buyPlan(6);
        $this->assertSame(449, (int) $order->tokens);
        $dates = DB::table('commerce_deliveries')->orderBy('period')->pluck('due_at')->all();
        $this->assertCount(6, $dates);
        $this->assertStringStartsWith('2027-02-28', $dates[1]);
        $this->assertStringStartsWith('2027-03-31', $dates[2]);
        $this->assertDatabaseCount('commerce_accesses', 2);
    }

    public function test_release_replaces_owned_tests_and_waits_without_partial_grants_if_stock_is_missing(): void
    {
        $offers = $this->release('2026-12', 3);
        $this->buy($offers[0]);
        $this->buyPlan();
        $this->assertDatabaseCount('commerce_accesses', 3);
        $this->assertTrue($this->commerce->hasAccess($this->student, $offers[2]));
        $this->travelTo(now()->setDate(2027, 1, 15)->addMinute());
        $this->artisan('commerce:process')->assertSuccessful();
        $this->assertSame(1, DB::table('commerce_deliveries')->whereNotNull('error')->count());
        $this->assertDatabaseCount('commerce_accesses', 3);
        $this->release('2027-01');
        $this->artisan('commerce:process')->assertSuccessful();
        $this->assertDatabaseCount('commerce_accesses', 5);
    }

    public function test_unready_plan_cannot_take_tokens_and_active_plans_do_not_stack(): void
    {
        $plan = CommercePlan::where('months', 3)->firstOrFail();
        $plan->update(['listed' => true]);
        $input = ['kind' => 'plan', 'method' => 'tokens', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()];
        $this->actingAs($this->student)->postJson(route('commerce.purchase'), $input)->assertStatus(409);
        $this->assertDatabaseCount('commerce_orders', 0);
        $this->release('2026-12');
        $this->buyPlan();
        $this->postJson(route('commerce.purchase'), $input)->assertStatus(409);
        $this->assertDatabaseCount('commerce_enrollments', 1);
    }

    public function test_scheduler_dry_run_and_disabled_switch_do_not_deliver_or_charge(): void
    {
        $this->release('2026-12');
        $this->buyPlan();
        $this->release('2027-01');
        $this->travelTo(now()->setDate(2027, 1, 15)->addMinute());
        $this->artisan('commerce:process --dry-run')->assertSuccessful();
        $this->assertDatabaseCount('commerce_accesses', 2);
        config(['commerce.enabled' => false]);
        $this->artisan('commerce:process')->assertSuccessful();
        $this->assertDatabaseCount('commerce_accesses', 2);
    }

    public function test_payos_checkout_redirects_directly_to_payment_link_and_falls_back_on_failure(): void
    {
        $offer = $this->offer('Direct payOS test');
        $otherOffer = $this->offer('Fallback payOS test');
        $requests = $this->mockPaymentRequests();
        $requests->expects($this->exactly(2))->method('create')->willReturnOnConsecutiveCalls(
            new CreatePaymentLinkResponse('970422', '123456789', 'Center', 49000, 'SAT', 1, 'VND', 'link', PaymentLinkStatus::PENDING, 'https://pay.payos.vn/web/direct-link', 'qr'),
            $this->throwException(new \RuntimeException('Temporary payOS outage'))
        );

        $this->actingAs($this->student)->post(route('commerce.purchase'), [
            'kind' => 'lifetime', 'method' => 'payos', 'offer_id' => $offer->id, 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect('https://pay.payos.vn/web/direct-link');

        $response = $this->post(route('commerce.purchase'), [
            'kind' => 'lifetime', 'method' => 'payos', 'offer_id' => $otherOffer->id, 'idempotency_key' => (string) Str::uuid(),
        ]);
        $fallbackOrder = CommerceOrder::where('offer_id', $otherOffer->id)->firstOrFail();
        $response->assertRedirect(route('commerce.orders.show', $fallbackOrder->ulid));
    }

    public function test_store_shows_current_release_and_plan_order_lists_delivered_tests(): void
    {
        $offers = $this->release('2026-12');
        CommercePlan::where('months', 3)->update(['listed' => true]);

        $this->get(route('commerce.store'))
            ->assertOk()
            ->assertSee('public-site')
            ->assertSee("Included in this month's release", false)
            ->assertSee($offers[0]->currentTest()->title)
            ->assertSee($offers[1]->currentTest()->title);

        $order = $this->buyPlan();
        $this->actingAs($this->student)->get(route('commerce.orders.show', $order->ulid))
            ->assertOk()
            ->assertSee('Unlocked right now')
            ->assertSee($offers[0]->currentTest()->title)
            ->assertSee($offers[1]->currentTest()->title);
    }

    public function test_wallet_topup_sanitizes_return_url_and_retains_safe_checkout_return(): void
    {
        config(['commerce.payments_enabled' => true, 'commerce.payos.client_id' => 'client', 'commerce.payos.api_key' => 'key', 'commerce.payos.checksum_key' => 'checksum']);
        $offer = $this->offer('Shortfall test');
        $safeReturn = '/checkout?kind=lifetime&offer_id='.$offer->id;

        $this->actingAs($this->student)->get(route('commerce.wallet', ['amount_vnd' => 50000, 'return' => 'https://evil.test/phish']))
            ->assertOk()
            ->assertDontSee('https://evil.test/phish');

        $this->get(route('commerce.wallet', ['amount_vnd' => 50000, 'return' => '//evil.test']))
            ->assertOk()
            ->assertDontSee('//evil.test');

        $this->get(route('commerce.wallet', ['amount_vnd' => 50000, 'return' => $safeReturn]))
            ->assertOk()
            ->assertSee('direct link back to finish your purchase')
            ->assertSee($safeReturn);

        $requests = $this->mockPaymentRequests();
        $requests->expects($this->once())->method('create')->willReturn(
            new CreatePaymentLinkResponse('970422', '123456789', 'Center', 50000, 'SAT', 1, 'VND', 'link', PaymentLinkStatus::PENDING, 'https://pay.payos.vn/web/topup', 'qr')
        );
        $this->post(route('commerce.purchase'), [
            'kind' => 'topup', 'method' => 'payos', 'amount_vnd' => 50000, 'return' => $safeReturn, 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect('https://pay.payos.vn/web/topup');

        $topupOrder = CommerceOrder::where('kind', 'topup')->latest('id')->firstOrFail();
        $this->assertSame($safeReturn, $topupOrder->snapshot['return_url'] ?? null);
        $this->commerce->confirmPayment((int) $topupOrder->id, 50000, 'ref-topup-return');

        $this->get(route('commerce.orders.show', $topupOrder->ulid))
            ->assertOk()
            ->assertSee('Continue to your purchase')
            ->assertSee($safeReturn);
    }

    public function test_score_report_and_progress_show_commerce_bridges_only_when_relevant(): void
    {
        $paidOffer = $this->offer('Bridge target test');
        $attempt = UserTest::create([
            'user_id' => $this->student->id,
            'test_id' => $paidOffer->test_id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'total_score' => 1280,
            'score_reading_writing' => 620,
            'score_math' => 660,
            'completed_at' => now(),
        ]);

        $this->actingAs($this->student)->get(route('student.scores.show', $attempt))
            ->assertOk()
            ->assertSee('Ready to measure your next score jump?');

        $this->actingAs($this->student)->get(route('student.progress'))
            ->assertOk()
            ->assertSee('Your score trajectory unlocks after 2+ full tests.');

        config(['commerce.enabled' => false]);
        $this->actingAs($this->student)->get(route('student.scores.show', $attempt))
            ->assertOk()
            ->assertDontSee('Ready to measure your next score jump?');
        $this->actingAs($this->student)->get(route('student.progress'))
            ->assertOk()
            ->assertDontSee('Your score trajectory unlocks after 2+ full tests.');

        config(['commerce.enabled' => true]);
        $this->buy($paidOffer);
        $this->actingAs($this->student)->get(route('student.scores.show', $attempt))
            ->assertOk()
            ->assertDontSee('Ready to measure your next score jump?');
        $this->actingAs($this->student)->get(route('student.progress'))
            ->assertOk()
            ->assertDontSee('Your score trajectory unlocks after 2+ full tests.');
    }

    public function test_invalid_topup_quote_redirects_to_wallet_with_old_input_and_error(): void
    {
        $this->actingAs($this->student)->get(route('commerce.checkout', ['kind' => 'topup', 'amount_vnd' => 25000]))
            ->assertRedirect(route('commerce.wallet').'#topup')
            ->assertSessionHasErrors('amount_vnd')
            ->assertSessionHasInput('_form', 'topup')
            ->assertSessionHasInput('amount_vnd', 25000);
    }

    public function test_unlisted_offer_with_consumed_pass_is_hidden_from_library_and_non_full_uses_lifetime_price(): void
    {
        $consumedOffer = $this->offer('Spent unlisted offer', false);
        $this->buy($consumedOffer, 'attempt');
        $start = $this->actingAs($this->student)->postJson('/engine/test/start/'.$consumedOffer->test_id, [])->assertOk();
        UserTest::whereKey($start->json('user_test_id'))->update(['status' => 'completed', 'completed_at' => now()]);
        $consumedOffer->update(['listed' => false]);

        $nonFullTest = ScoringFormBuilder::normalFull('Module only offer');
        $nonFullTest->forceFill(['created_by' => $this->admin->id, 'is_public' => true, 'test_type' => Test::TYPE_MODULE_ONLY])->save();
        CommerceOffer::create(['test_id' => $nonFullTest->id, 'listed' => true, 'is_free' => false]);

        $this->actingAs($this->student)->get(route('home.practice'))
            ->assertOk()
            ->assertDontSee('Spent unlisted offer')
            ->assertSee('Module only offer')
            ->assertSee('from 49 tokens');
    }

    public function test_pending_payos_reconcile_recovers_checkout_url_and_disabled_webhook_returns_503(): void
    {
        $this->postJson(route('commerce.webhook'), ['code' => '00'])->assertStatus(503);

        $requests = $this->mockPaymentRequests();
        $order = $this->pending();
        $requests->expects($this->never())->method('create');
        $requests->expects($this->once())->method('get')->with($order->id)
            ->willReturn(new PaymentLink('payosLinkId99', $order->id, 50000, 0, 50000, PaymentLinkStatus::PENDING, now()->toIso8601String(), []));

        $this->commerce->reconcile($order);
        $this->assertSame('https://pay.payos.vn/web/payosLinkId99', $order->fresh()->checkout_url);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_store_and_wallet_gate_plan_links_and_disable_topup_controls_when_payments_off(): void
    {
        $this->offer('Standalone store offer');
        CommercePlan::query()->update(['listed' => false]);

        $this->actingAs($this->student)->get(route('commerce.store'))
            ->assertOk()
            ->assertDontSee('What if a monthly release includes a test I already own?');

        $this->actingAs($this->student)->get(route('commerce.wallet'))
            ->assertOk()
            ->assertDontSee('id="deliveries"', false)
            ->assertDontSee('Explore monthly plans')
            ->assertDontSee('Browse more tests')
            ->assertSee('<fieldset class="commerce-topup-controls" disabled', false);

        CommercePlan::where('months', 3)->update(['listed' => true]);
        config(['commerce.payments_enabled' => true, 'commerce.payos.client_id' => 'client', 'commerce.payos.api_key' => 'key', 'commerce.payos.checksum_key' => 'checksum']);

        $this->actingAs($this->student)->get(route('commerce.store'))
            ->assertOk()
            ->assertSee('What if a monthly release includes a test I already own?');

        $this->actingAs($this->student)->get(route('commerce.wallet'))
            ->assertOk()
            ->assertSee('id="deliveries"', false)
            ->assertSee('Explore monthly plans')
            ->assertSee('class="commerce-topup-controls"', false)
            ->assertDontSee('<fieldset class="commerce-topup-controls" disabled', false);
    }

    public function test_store_shows_free_vs_tokens_anchor_and_gates_referral_hook(): void
    {
        $this->offer('Tier anchor test');
        config([
            'commerce.referral_tokens' => 0,
            'commerce.support.facebook' => 'dfetsat',
        ]);

        $this->actingAs($this->student)->get(route('commerce.store'))
            ->assertOk()
            ->assertSee('Free forever')
            ->assertSee('Unlocked with tokens')
            ->assertDontSee('Can I earn tokens by referring a friend?')
            ->assertSee('https://facebook.com/dfetsat', false);

        $this->actingAs($this->student)->get(route('commerce.wallet'))
            ->assertOk()
            ->assertDontSee('id="referral"', false);

        config(['commerce.referral_tokens' => 20]);

        $this->actingAs($this->student)->get(route('commerce.store'))
            ->assertOk()
            ->assertSee('Can I earn tokens by referring a friend?');

        $this->actingAs($this->student)->get(route('commerce.wallet'))
            ->assertOk()
            ->assertSee('id="referral"', false)
            ->assertSee('Invite a friend, earn 20 tokens')
            ->assertSee('20,000 VND value');
    }

    public function test_store_shows_test_composition_disclosure_and_wallet_shows_access_strip(): void
    {
        $offer = $this->offer('Composed Store Test');
        $section = Section::create([
            'test_id' => $offer->test_id,
            'name' => 'Math',
            'type' => 'math',
            'order' => 1,
            'created_by' => $offer->test->created_by,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'difficulty_level' => 'standard',
            'duration_minutes' => 35,
            'total_questions' => 1,
            'order' => 1,
            'created_by' => $offer->test->created_by,
        ]);
        $module->sections()->syncWithoutDetaching([$section->id]);
        $question = Question::create([
            'stem' => 'Solve 2x = 8.',
            'question_type' => 'multiple_choice',
            'difficulty' => 'easy',
            'section_type' => 'math',
            'skill_domain' => 'algebra',
            'is_complete' => true,
            'created_by' => $offer->test->created_by,
        ]);
        $module->questions()->attach($question->id, ['position' => 1]);

        $this->actingAs($this->student)->get(route('commerce.store'))
            ->assertOk()
            ->assertSee('View test composition')
            ->assertSeeText('27 Easy')
            ->assertSee('Top domains:')
            ->assertSee('Algebra');

        $adaptiveTest = Test::create([
            'title' => 'Adaptive Store Test',
            'test_type' => Test::TYPE_ADAPTIVE_FULL,
            'status' => 'active',
            'is_public' => true,
            'created_by' => $this->admin->id,
        ]);
        $adaptiveSection = Section::create([
            'test_id' => $adaptiveTest->id,
            'name' => 'Math',
            'type' => 'math',
            'order' => 1,
            'created_by' => $this->admin->id,
        ]);
        $adaptiveModule = Module::create([
            'section_id' => $adaptiveSection->id,
            'module_number' => 1,
            'difficulty_level' => 'standard',
            'duration_minutes' => 35,
            'total_questions' => 1,
            'order' => 1,
            'created_by' => $this->admin->id,
        ]);
        $adaptiveModule->sections()->syncWithoutDetaching([$adaptiveSection->id]);
        $adaptiveModule->questions()->attach($question->id, ['position' => 1]);
        CommerceOffer::create(['test_id' => $adaptiveTest->id, 'listed' => true, 'is_free' => false]);

        $this->actingAs($this->student)->get(route('commerce.store'))
            ->assertOk()
            ->assertSee('View adaptive question pool');

        $unlistedFreeOffer = $this->offer('Unlisted Free Test');
        $unlistedFreeOffer->update(['listed' => false, 'is_free' => true]);

        $this->post(route('public-trial.start'), ['test_ulid' => $unlistedFreeOffer->test->ulid])
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertDatabaseCount('user_tests', 0);
        $this->actingAs($this->student)->postJson('/engine/test/start/'.$unlistedFreeOffer->test_id, [])->assertNotFound();

        $this->actingAs($this->student)->get(route('commerce.wallet'))
            ->assertOk()
            ->assertSee('commerce-access-strip', false)
            ->assertSee('Free store tests')
            ->assertSee('Never expires');
    }

    public function test_admin_discovers_non_commerce_tests_and_modules_when_commerce_is_enabled(): void
    {
        config(['commerce.enabled' => true]);

        $this->offer('Listed Commerce Test');

        $plainTest = Test::create([
            'title' => 'Plain Non-Commerce Test',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
            'is_public' => true,
            'created_by' => $this->admin->id,
        ]);
        $section = Section::create([
            'test_id' => $plainTest->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
            'created_by' => $this->admin->id,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'key' => 'PLAIN_MOD_1',
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 35,
            'total_questions' => 1,
            'order' => 1,
            'created_by' => $this->admin->id,
        ]);

        $this->assertTrue(Test::discoverableTo($this->admin)->whereKey($plainTest->id)->exists());
        $this->assertTrue(Module::discoverableTo($this->admin)->whereKey($module->id)->exists());
    }
}
