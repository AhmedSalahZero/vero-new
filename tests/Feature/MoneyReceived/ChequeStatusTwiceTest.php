<?php

namespace Tests\Feature\MoneyReceived;

use App\Http\Controllers\MoneyReceivedController;
use App\Http\Requests\ApplyCollectionToChequeRequest;
use App\Models\Cheque;
use App\Models\MoneyReceived;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\LetterOfGuarantee\LgCommissionTestCase;

/**
 * A cheque status button that reaches the server twice (two clicks, two tabs, a page left open)
 * must change the cheque once. "Collected" twice put the 50,000 in the bank twice.
 *
 * Built on the LG test base only for its company, bank, current account and user.
 */
class ChequeStatusTwiceTest extends LgCommissionTestCase
{
    private const CHANGED = 'The status of this cheque has already changed. Refresh the page to see its current status.';

    private const NOT_OURS = 'No valid cheques were sent. Close the modal and use Send Under Collection from the row again.';

    private const CHANGED_IN_BATCH = 'Cheque :number was not saved because its status has already changed. Cheques saved before it: :count. Refresh the page to see the current status.';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();
        DB::table('current_account_bank_statements')->insert([
            'financial_institution_account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'date' => '2026-11-01',
            'full_date' => '2026-11-01 00:00:00',
            'is_beginning_balance' => 1,
            'beginning_balance' => 0,
            'debit' => 200000,
            'end_balance' => 200000,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_second_collected_is_refused_and_the_bank_gets_the_money_once(): void
    {
        $cheque = $this->receivedCheque(Cheque::UNDER_COLLECTION);

        $this->collect($cheque)->assertJson(['status' => true]);
        $second = $this->collect($cheque);

        $this->assertSame(Cheque::COLLECTED, $this->chequeStatus($cheque));
        $this->assertSame(1, $this->deposits($cheque));
        // The page sends it through the .submit-form-btn handler, which shows res.message when status is false.
        $second->assertJson(['status' => false, 'message' => __(self::CHANGED)]);
    }

    public function test_a_collected_from_a_page_read_before_the_first_one_is_refused(): void
    {
        $cheque = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $readBefore = MoneyReceived::with('cheque')->findOrFail($cheque);

        $this->collect($cheque)->assertJson(['status' => true]);
        $second = $this->callController(function (Request $request) use ($readBefore) {
            return app(MoneyReceivedController::class)->applyCollection($this->company, ApplyCollectionToChequeRequest::createFrom($request), $readBefore);
        }, ['actual_collection_date' => '2026-12-10']);

        $this->assertSame(1, $this->deposits($cheque));
        $this->assertSame(__(self::CHANGED), $second->getSession()->get('fail'));
    }

    public function test_return_to_safe_from_an_old_page_does_not_touch_a_collected_cheque(): void
    {
        $cheque = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $readBefore = MoneyReceived::with('cheque')->findOrFail($cheque);
        $this->collect($cheque)->assertJson(['status' => true]);

        $second = $this->callController(fn (Request $request) => app(MoneyReceivedController::class)->sendToSafe($this->company, $request, $readBefore));

        $this->assertSame(Cheque::COLLECTED, $this->chequeStatus($cheque));
        $this->assertSame(1, $this->deposits($cheque));
        $this->assertSame(__(self::CHANGED), $second->getSession()->get('fail'));
    }

    public function test_rejected_from_an_old_page_does_not_touch_a_collected_cheque(): void
    {
        $cheque = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $readBefore = MoneyReceived::with('cheque')->findOrFail($cheque);
        $this->collect($cheque)->assertJson(['status' => true]);

        $second = $this->callController(fn (Request $request) => app(MoneyReceivedController::class)->sendToSafeAsRejected($this->company, $request, $readBefore));

        $this->assertSame(Cheque::COLLECTED, $this->chequeStatus($cheque));
        $this->assertSame(1, $this->deposits($cheque));
        $this->assertSame(__(self::CHANGED), $second->getSession()->get('fail'));
    }

    public function test_return_to_safe_and_rejected_still_work_on_a_cheque_under_collection(): void
    {
        $toSafe = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $toRejected = $this->receivedCheque(Cheque::UNDER_COLLECTION);

        $this->post($this->url('cheque.send.to.safe', $toSafe))->assertSessionHas('success');
        $this->post($this->url('cheque.send.to.rejected.safe', $toRejected))->assertSessionHas('success');

        $this->assertSame(Cheque::IN_SAFE, $this->chequeStatus($toSafe));
        $this->assertSame(Cheque::REJECTED, $this->chequeStatus($toRejected));
    }

    public function test_a_second_back_to_under_collection_is_refused(): void
    {
        $cheque = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $this->collect($cheque)->assertJson(['status' => true]);

        $this->from('/')->post($this->url('cheque.send.to.under.collection', $cheque))->assertSessionHas('success');
        $second = $this->from('/')->post($this->url('cheque.send.to.under.collection', $cheque));

        $this->assertSame(Cheque::UNDER_COLLECTION, $this->chequeStatus($cheque));
        $this->assertSame(0, $this->deposits($cheque));
        $second->assertSessionHas('fail', __(self::CHANGED));
    }

    public function test_the_three_buttons_no_longer_answer_a_get(): void
    {
        $cheque = $this->receivedCheque(Cheque::UNDER_COLLECTION);

        $this->get($this->url('cheque.send.to.safe', $cheque))->assertStatus(405);
        $this->get($this->url('cheque.send.to.rejected.safe', $cheque))->assertStatus(405);
        $this->get($this->url('cheque.send.to.under.collection', $cheque))->assertStatus(405);
        $this->assertSame(Cheque::UNDER_COLLECTION, $this->chequeStatus($cheque));
    }

    public function test_send_to_collection_refuses_the_whole_batch_when_one_cheque_is_collected(): void
    {
        $inSafe = $this->receivedCheque(Cheque::IN_SAFE);
        $collected = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $this->collect($collected)->assertJson(['status' => true]);
        $number = Cheque::where('money_received_id', $collected)->value('cheque_number');

        $response = $this->sendToCollection([$inSafe, $collected]);

        // The modal shows res.msg, then goes to res.pageLink, on success and on failure alike.
        $response->assertJson([
            'status' => false,
            'msg' => __('These cheques are already collected: :numbers. Nothing was saved.', ['numbers' => $number]),
        ]);
        $this->assertNotEmpty($response->json('pageLink'));
        $this->assertSame(Cheque::IN_SAFE, $this->chequeStatus($inSafe));
        $this->assertSame(Cheque::COLLECTED, $this->chequeStatus($collected));
        $this->assertSame(1, $this->deposits($collected));
    }

    public function test_send_to_collection_still_works_for_cheques_in_the_safe_and_twice_in_a_row(): void
    {
        $inSafe = $this->receivedCheque(Cheque::IN_SAFE);

        $this->sendToCollection([$inSafe])->assertJson(['status' => true]);
        $this->sendToCollection([$inSafe])->assertJson(['status' => true]);

        $this->assertSame(Cheque::UNDER_COLLECTION, $this->chequeStatus($inSafe));
        $this->assertSame($this->account->account_number, Cheque::where('money_received_id', $inSafe)->value('account_number'));
    }

    public function test_a_cheque_collected_by_another_tab_during_the_batch_is_not_sent_back_to_collection(): void
    {
        $inSafe = $this->receivedCheque(Cheque::IN_SAFE);
        $raced = $this->receivedCheque(Cheque::UNDER_COLLECTION);
        $racedNumber = Cheque::where('money_received_id', $raced)->value('cheque_number');
        // Another tab collects the second cheque while the first one of the batch is being saved.
        Cheque::updated(function (Cheque $cheque) use ($inSafe, $raced) {
            if ((int) $cheque->money_received_id === $inSafe) {
                DB::table('cheques')->where('money_received_id', $raced)->update(['status' => Cheque::COLLECTED]);
            }
        });

        $response = $this->sendToCollection([$inSafe, $raced]);

        $this->assertSame(Cheque::UNDER_COLLECTION, $this->chequeStatus($inSafe));
        $this->assertSame(Cheque::COLLECTED, $this->chequeStatus($raced));
        $response->assertJson(['status' => false, 'msg' => __(self::CHANGED_IN_BATCH, ['number' => $racedNumber, 'count' => 1])]);
        $this->assertNotEmpty($response->json('pageLink'));
    }

    public function test_send_to_collection_refuses_another_companys_cheques_without_naming_them(): void
    {
        [$mine, $mineAccount, $mineBank] = [$this->company, $this->account, $this->bankId];
        $this->buildCompany(withOdoo: false);
        $otherCollected = $this->receivedCheque(Cheque::COLLECTED);
        $otherInSafe = $this->receivedCheque(Cheque::IN_SAFE);
        $otherNumber = Cheque::where('money_received_id', $otherCollected)->value('cheque_number');
        [$this->company, $this->account, $this->bankId] = [$mine, $mineAccount, $mineBank];

        $first = $this->sendToCollection([$otherCollected]);
        $second = $this->sendToCollection([$otherInSafe]);

        $first->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));
        $this->assertStringNotContainsString($otherNumber, $first->getContent());
        $second->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));
        $this->assertSame(Cheque::IN_SAFE, $this->chequeStatus($otherInSafe));
        $this->assertNull(Cheque::where('money_received_id', $otherInSafe)->value('account_number'));
    }

    public function test_send_to_collection_refuses_a_batch_that_mixes_in_another_companys_cheque(): void
    {
        $mineInSafe = $this->receivedCheque(Cheque::IN_SAFE);
        [$mine, $mineAccount, $mineBank] = [$this->company, $this->account, $this->bankId];
        $this->buildCompany(withOdoo: false);
        $otherInSafe = $this->receivedCheque(Cheque::IN_SAFE);
        [$this->company, $this->account, $this->bankId] = [$mine, $mineAccount, $mineBank];

        $this->sendToCollection([$mineInSafe, $otherInSafe])->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));

        $this->assertSame(Cheque::IN_SAFE, $this->chequeStatus($mineInSafe));
        $this->assertSame(Cheque::IN_SAFE, $this->chequeStatus($otherInSafe));
    }

    /** The collection modal posts through the .submit-form-btn handler (ajax). */
    private function collect(int $moneyReceivedId): TestResponse
    {
        return $this->from('/')->post($this->url('cheque.apply.collection', $moneyReceivedId), ['actual_collection_date' => '2026-12-10'], $this->ajax());
    }

    /** The Send To Collection modal posts with $.ajax (.ajax-send-cheques-to-collection). */
    private function sendToCollection(array $ids): TestResponse
    {
        return $this->from('/')->post(route('cheque.send.to.collection', ['company' => $this->company->id]), [
            'cheques' => implode(',', $ids),
            'deposit_date' => '2026-12-05',
            'drawl_bank_id' => $this->bankId,
            'account_type' => 27,
            'account_number' => $this->account->account_number,
            'clearance_days' => 2,
        ], $this->ajax());
    }

    private function ajax(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json, text/javascript, */*; q=0.01'];
    }

    private function url(string $name, int $moneyReceivedId): string
    {
        return route($name, ['company' => $this->company->id, 'moneyReceived' => $moneyReceivedId]);
    }

    /** Calls the controller the way the route does, with the company in the address (the statement code reads it from there). */
    private function callController(callable $call, array $data = [])
    {
        $request = Request::create('/en/'.$this->company->id.'/money-received', 'POST', $data);
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);

        return $call($request);
    }

    private function chequeStatus(int $moneyReceivedId): string
    {
        return Cheque::where('money_received_id', $moneyReceivedId)->value('status');
    }

    private function deposits(int $moneyReceivedId): int
    {
        return DB::table('current_account_bank_statements')
            ->where('money_received_id', $moneyReceivedId)
            ->where('debit', '>', 0)
            ->count();
    }

    private function receivedCheque(string $status): int
    {
        $moneyReceived = MoneyReceived::create([
            'type' => MoneyReceived::CHEQUE,
            'money_type' => 'money-received',
            'partner_id' => $this->partnerId,
            'received_amount' => 50000,
            'amount_in_invoice_currency' => 50000,
            'currency' => 'EGP',
            'receiving_currency' => 'EGP',
            'receiving_date' => '2026-12-01',
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'exchange_rate' => 1,
        ]);

        $deposited = in_array($status, [Cheque::UNDER_COLLECTION, Cheque::COLLECTED], true);
        $moneyReceived->cheque()->create([
            'status' => $status,
            'cheque_number' => 'TW-'.substr(uniqid(), -6),
            'drawee_bank_id' => null,
            'due_date' => '2026-12-05',
            'company_id' => $this->company->id,
            'deposit_date' => $deposited ? '2026-12-05' : null,
            'drawl_bank_id' => $deposited ? $this->bankId : null,
            'account_type' => $deposited ? 27 : '',
            'account_number' => $deposited ? $this->account->account_number : null,
            'clearance_days' => $deposited ? 2 : null,
        ]);

        return $moneyReceived->id;
    }
}
