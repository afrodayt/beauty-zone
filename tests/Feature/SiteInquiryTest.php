<?php

namespace Tests\Feature;

use App\Models\SiteInquiry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesPublicInquiryCapacity;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * Order form (stage 3). Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 */
class SiteInquiryTest extends TestCase
{
    use RefreshDatabase;
    use UsesPublicInquiryCapacity;
    use UsesSitePrices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePublicInquiryCapacity();
        $this->usePrices([
            ['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 12050],
            ['id' => 'test-hifu-hidden', 'service_id' => 'hifu', 'label' => 'Skrytá položka', 'price_cents' => 5000, 'hidden' => true],
        ]);
    }

    public function test_the_form_page_preselects_a_service_and_a_price_item(): void
    {
        $data = $this->pageData($this->get('/objednavka?sluzba=hifu-lifting&polozka=test-hifu-face'));

        $this->assertSame('inquiry', $data['page']);
        $this->assertSame('hifu', $data['inquiry']['serviceId']);
        $this->assertSame('test-hifu-face', $data['inquiry']['priceId']);
        $this->assertSame('/objednavka', $data['inquiry']['submitUrl']);
    }

    public function test_the_form_page_ignores_unknown_or_hidden_choices(): void
    {
        $data = $this->pageData($this->get('/objednavka?sluzba=neexistuje&polozka=test-hifu-face'));
        $this->assertNull($data['inquiry']['serviceId']);
        $this->assertNull($data['inquiry']['priceId']);

        $data = $this->pageData($this->get('/objednavka?sluzba=hifu-lifting&polozka=test-hifu-hidden'));
        $this->assertSame('hifu', $data['inquiry']['serviceId']);
        $this->assertNull($data['inquiry']['priceId']);

        // An item of another service is not preselected either.
        $data = $this->pageData($this->get('/objednavka?sluzba=peelingy&polozka=test-hifu-face'));
        $this->assertSame('peeling', $data['inquiry']['serviceId']);
        $this->assertNull($data['inquiry']['priceId']);

        $data = $this->pageData($this->get('/objednavka?sluzba[]=x'));
        $this->assertNull($data['inquiry']['serviceId']);
    }

    public function test_the_modal_form_gets_the_same_data_as_the_form_page(): void
    {
        $query = '?sluzba=hifu-lifting&polozka=test-hifu-face';
        $response = $this->getJson('/objednavka/formular'.$query)->assertOk();

        $this->assertSame($this->pageData($this->get('/objednavka'.$query)), $response->json());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function test_the_form_offers_only_visible_price_items(): void
    {
        $prices = array_column($this->pageData($this->get('/objednavka'))['prices'], 'items', 'serviceId');

        $this->assertSame(['test-hifu-face'], array_column($prices['hifu'], 'id'));
        $this->assertSame([], $prices['peeling']);
    }

    public function test_it_saves_a_request_for_a_service_without_a_price_item(): void
    {
        $response = $this->submit(['service_id' => 'peeling', 'price_id' => null, 'expected_price_cents' => null]);

        $response->assertCreated()->assertJson([
            'code' => 'received',
            'inquiry' => ['serviceName' => 'Peelingy', 'priceLabel' => null, 'priceFormatted' => null],
        ]);
        $inquiry = SiteInquiry::query()->sole();
        $this->assertSame('peeling', $inquiry->service_id);
        $this->assertSame('Peelingy', $inquiry->service_name);
        $this->assertNull($inquiry->price_id);
        $this->assertNull($inquiry->price_cents);
        $this->assertSame('+421900000001', $inquiry->phone);
    }

    public function test_it_saves_the_chosen_item_with_a_snapshot_of_the_confirmed_amount(): void
    {
        $response = $this->submit();

        $response->assertCreated()->assertJsonPath('inquiry.priceFormatted', "120,50\u{00A0}€");
        $inquiry = SiteInquiry::query()->sole();
        $this->assertSame(['hifu', 'HIFU lifting', 'test-hifu-face', 'Testovacia položka', 12050], [
            $inquiry->service_id, $inquiry->service_name, $inquiry->price_id, $inquiry->price_label, $inquiry->price_cents,
        ]);

        // The snapshot stays when the price list changes later.
        $this->usePrices([['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Iný názov', 'price_cents' => 99]]);
        $this->assertSame(12050, $inquiry->fresh()->price_cents);
    }

    public function test_optional_fields_are_saved_when_given(): void
    {
        $date = CarbonImmutable::today('Europe/Bratislava')->addDays(3)->toDateString();

        $this->submit(['preferred_date' => $date, 'comment' => "  Prvý riadok\r\nDruhý riadok  "])->assertCreated();

        $inquiry = SiteInquiry::query()->sole();
        $this->assertSame($date, $inquiry->preferred_date->toDateString());
        $this->assertSame("Prvý riadok\nDruhý riadok", $inquiry->comment);
    }

    public function test_name_and_phone_are_required(): void
    {
        $this->submit(['name' => '  ', 'phone' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'Zadajte svoje meno.', 'phone' => 'Zadajte telefónne číslo.']);

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidPhones(): iterable
    {
        yield 'national without country code' => ['0900 000 001'];
        yield 'letters' => ['+421 abc 000 001'];
        yield 'too short' => ['+421 123'];
        yield 'too long' => ['+421 900 000 001 234 567'];
        yield 'leading zero country code' => ['+0421 900 000 001'];
    }

    #[DataProvider('invalidPhones')]
    public function test_an_invalid_phone_is_rejected(string $phone): void
    {
        $this->submit(['phone' => $phone])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone' => 'Zadajte telefónne číslo s predvoľbou krajiny, napr. +421 912 345 678.']);

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_international_phone_formats_are_normalized(): void
    {
        $this->submit(['phone' => '00420 (601) 000-002'])->assertCreated();
        $this->submit(['phone' => '+421 (0) 900 000 003'])->assertCreated();
        // Pasted numbers may hold no-break or narrow no-break spaces, also inside the brackets.
        $this->submit(['phone' => "+421\u{00A0}(\u{00A0}0\u{00A0})\u{00A0}900\u{202F}000\u{202F}004"])->assertCreated();
        $this->submit(['phone' => "+421 (\u{202F}0\u{202F}) 900 000 005"])->assertCreated();

        $this->assertSame(['+420601000002', '+421900000003', '+421900000004', '+421900000005'], SiteInquiry::query()->orderBy('id')->pluck('phone')->all());
    }

    public function test_a_hidden_price_item_is_rejected(): void
    {
        $this->submit(['price_id' => 'test-hifu-hidden', 'expected_price_cents' => 5000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price_id']);

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_an_unknown_service_or_an_item_of_another_service_is_rejected(): void
    {
        $this->submit(['service_id' => 'neexistuje'])->assertUnprocessable()->assertJsonValidationErrors(['service_id']);
        $this->submit(['service_id' => 'peeling'])->assertUnprocessable()->assertJsonValidationErrors(['price_id']);

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_a_service_without_amounts_cannot_be_sent_with_a_made_up_price(): void
    {
        $this->submit(['service_id' => 'peeling', 'price_id' => 'vymyslena', 'expected_price_cents' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price_id']);

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_a_changed_price_is_returned_for_confirmation_and_nothing_is_saved(): void
    {
        $this->usePrices([['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 13000]]);

        $this->submit(['expected_price_cents' => 12050])
            ->assertStatus(409)
            ->assertJson([
                'code' => 'price_changed',
                'price' => ['id' => 'test-hifu-face', 'priceCents' => 13000, 'priceFormatted' => "130\u{00A0}€"],
            ]);
        $this->assertSame(0, SiteInquiry::query()->count());

        // The visitor confirms the new amount: a new attempt with the same data saves it.
        $this->submit(['expected_price_cents' => 13000])->assertCreated();
        $this->assertSame(13000, SiteInquiry::query()->sole()->price_cents);
    }

    public function test_a_missing_confirmed_amount_counts_as_a_price_change(): void
    {
        $this->submit(['expected_price_cents' => null])->assertStatus(409)->assertJsonPath('code', 'price_changed');

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_the_amount_from_the_browser_is_never_saved(): void
    {
        $this->submit(['expected_price_cents' => 1])->assertStatus(409);
        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_repeating_the_same_attempt_does_not_create_a_duplicate(): void
    {
        $payload = $this->payload();

        $this->postJson('/objednavka', $payload)->assertCreated();
        // Second click or a retry after a timeout: same key, same data (sequential, not a race).
        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('code', 'received');

        $this->assertSame(1, SiteInquiry::query()->count());
    }

    public function test_a_repeated_attempt_is_answered_even_if_the_item_was_withdrawn_meanwhile(): void
    {
        $payload = $this->payload();
        $this->postJson('/objednavka', $payload)->assertCreated();

        $this->usePrices([]);

        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('inquiry.priceLabel', 'Testovacia položka');
        $this->assertSame(1, SiteInquiry::query()->count());
    }

    public function test_a_key_reused_for_different_data_is_refused(): void
    {
        $payload = $this->payload();
        $this->postJson('/objednavka', $payload)->assertCreated();

        $this->postJson('/objednavka', [...$payload, 'name' => 'Iné Meno'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');

        $this->assertSame('Testovacie Meno', SiteInquiry::query()->sole()->name);
    }

    public function test_a_key_reused_with_another_confirmed_amount_is_refused(): void
    {
        $payload = $this->payload();
        $this->postJson('/objednavka', $payload)->assertCreated();

        $this->postJson('/objednavka', [...$payload, 'expected_price_cents' => 13000])
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame(12050, SiteInquiry::query()->sole()->price_cents);
    }

    public function test_a_repeated_attempt_is_answered_after_the_preferred_date_has_passed(): void
    {
        $today = CarbonImmutable::today('Europe/Bratislava');
        $this->travelTo($today->setTime(9, 0)->utc());
        $payload = $this->payload(['preferred_date' => $today->toDateString()]);
        $this->postJson('/objednavka', $payload)->assertCreated();

        // The answer was lost before midnight and the visitor retries after it.
        $this->travelTo($today->addDay()->setTime(0, 5));

        $this->postJson('/objednavka', $payload)->assertOk();
        $this->assertSame(1, SiteInquiry::query()->count());
        $this->postJson('/objednavka', $this->payload(['preferred_date' => $today->toDateString()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferred_date' => 'Preferovaný dátum nemôže byť v minulosti.']);
    }

    public function test_a_unique_key_violation_on_insert_is_answered_as_the_saved_attempt(): void
    {
        // Simulates the other request of a simultaneous pair winning between the lookup and the
        // insert. This checks the code path, not a real race.
        $payload = $this->payload();
        SiteInquiry::creating(function (SiteInquiry $inquiry): void {
            SiteInquiry::flushEventListeners();
            DB::table('site_inquiries')->insert([
                ...$inquiry->getAttributes(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('code', 'received');
        $this->assertSame(1, SiteInquiry::query()->count());
    }

    public function test_a_past_or_far_future_date_is_rejected(): void
    {
        $today = CarbonImmutable::today('Europe/Bratislava');

        $this->submit(['preferred_date' => $today->subDay()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferred_date' => 'Preferovaný dátum nemôže byť v minulosti.']);
        $this->submit(['preferred_date' => $today->addYear()->addDay()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferred_date']);
        $this->submit(['preferred_date' => '24.12.2026'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferred_date' => 'Zadajte platný dátum.']);

        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_a_too_long_comment_is_rejected(): void
    {
        $this->submit(['comment' => str_repeat('a', 1001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['comment']);
    }

    public function test_non_string_input_is_rejected_without_an_error_page(): void
    {
        $this->submit(['name' => ['x'], 'phone' => 123, 'service_id' => ['hifu']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'phone', 'service_id']);
    }

    public function test_a_missing_or_malformed_key_is_rejected(): void
    {
        $this->submit(['idempotency_key' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $payload = $this->payload();
        unset($payload['idempotency_key']);
        $this->postJson('/objednavka', $payload)->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_the_form_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->submit(['idempotency_key' => (string) Str::uuid()])->assertCreated();
        }

        $this->submit(['idempotency_key' => (string) Str::uuid()])->assertStatus(429);
        $this->assertSame(10, SiteInquiry::query()->count());
    }

    public function test_a_free_item_is_confirmed_as_zero_not_as_missing(): void
    {
        $this->usePrices([['id' => 'test-free', 'service_id' => 'hifu', 'label' => 'Zadarmo', 'price_cents' => 0]]);

        $this->submit(['price_id' => 'test-free', 'expected_price_cents' => null])->assertStatus(409);
        $this->submit(['price_id' => 'test-free', 'expected_price_cents' => 0])->assertCreated();
        $this->assertSame(0, SiteInquiry::query()->sole()->price_cents);
    }

    public function test_responses_do_not_echo_personal_data(): void
    {
        $response = $this->submit(['comment' => 'Syntetická poznámka']);

        foreach (['Testovacie Meno', '900000001', 'Syntetická poznámka'] as $needle) {
            $this->assertStringNotContainsString($needle, json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_the_form_page_is_available(): void
    {
        $this->get('/objednavka')->assertOk()->assertSee('<title>Objednať sa | Beauty Zone Poprad</title>', false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function submit(array $overrides = []): TestResponse
    {
        return $this->postJson('/objednavka', $this->payload($overrides));
    }

    /**
     * Synthetic visitor: not a real person or phone number.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'service_id' => 'hifu',
            'price_id' => 'test-hifu-face',
            'expected_price_cents' => 12050,
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            'preferred_date' => \Carbon\CarbonImmutable::today('Europe/Bratislava')->addDay()->toDateString(),
            'comment' => null,
            ...$overrides,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(TestResponse $response): array
    {
        $response->assertOk();
        preg_match('#<script type="application/json" id="bz-page-data">(.*?)</script>#s', $response->getContent(), $match);

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
