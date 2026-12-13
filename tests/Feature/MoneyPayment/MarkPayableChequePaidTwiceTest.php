<?php

namespace Tests\Feature\MoneyPayment;

use App\Models\AccountType;
use App\Models\CashExpense;
use App\Models\MoneyPayment;
use App\Models\PayableCheque;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\LetterOfGuarantee\LgCommissionTestCase;

/**
 * "Paid" on a payable cheque that reaches the server twice (two tabs, a page left open) must not
 * mark it paid again. The second request moved the payment date and the bank movement to its own
 * date, and for a company with Odoo it posted the payment a second time.
 *
 * Both modals post with $.ajax and read res.msg, then go to res.pageLink, on success and on failure.
 * Built on the LG test base only for its company, bank, current account and user.
 */
class MarkPayableChequePaidTwiceTest extends LgCommissionTestCase
{
    private const ALREADY_PAID = 'These cheques are already marked as paid: :numbers. Nothing was saved.';

    private const NOT_OURS = 'Some of the selected cheques were not found. Refresh the page and select them again.';

    private const CHANGED_IN_BATCH = 'Cheque :number was not saved because its status has already changed. Cheques saved before it: :count. Refresh the page to see the current status.';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();
        $this->openingBalance();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_second_paid_on_a_money_payment_cheque_is_refused_and_keeps_the_first_date(): void
    {
        $payment = $this->pendingMoneyPayment();

        $this->markMoneyPayments([$payment->id], '2026-12-05')->assertJson(['status' => true]);
        $second = $this->markMoneyPayments([$payment->id], '2026-12-08');

        $this->assertPaidOn($payment->fresh(), '2026-12-05');
        $this->assertRefused($second, __(self::ALREADY_PAID, ['numbers' => $payment->payableCheque->cheque_number]));
    }

    public function test_a_money_payment_batch_with_one_paid_cheque_changes_nothing(): void
    {
        $paid = $this->pendingMoneyPayment();
        $pending = $this->pendingMoneyPayment();
        $this->markMoneyPayments([$paid->id], '2026-12-05')->assertJson(['status' => true]);

        $response = $this->markMoneyPayments([$pending->id, $paid->id], '2026-12-08');

        $this->assertTrue($pending->fresh()->payableCheque->isPending());
        $this->assertPaidOn($paid->fresh(), '2026-12-05');
        $this->assertRefused($response, __(self::ALREADY_PAID, ['numbers' => $paid->payableCheque->cheque_number]));
    }

    public function test_a_second_paid_on_a_cash_expense_cheque_is_refused_and_keeps_the_first_date(): void
    {
        $expense = $this->pendingCashExpense();

        $this->markCashExpenses([$expense->id], '2026-12-05')->assertJson(['status' => true]);
        $second = $this->markCashExpenses([$expense->id], '2026-12-08');

        $this->assertPaidOn($expense->fresh(), '2026-12-05');
        $this->assertRefused($second, __(self::ALREADY_PAID, ['numbers' => $expense->payableCheque->cheque_number]));
    }

    public function test_a_cash_expense_batch_with_one_paid_cheque_changes_nothing(): void
    {
        $paid = $this->pendingCashExpense();
        $pending = $this->pendingCashExpense();
        $this->markCashExpenses([$paid->id], '2026-12-05')->assertJson(['status' => true]);

        $response = $this->markCashExpenses([$pending->id, $paid->id], '2026-12-08');

        $this->assertTrue($pending->fresh()->payableCheque->isPending());
        $this->assertPaidOn($paid->fresh(), '2026-12-05');
        $this->assertRefused($response, __(self::ALREADY_PAID, ['numbers' => $paid->payableCheque->cheque_number]));
    }

    public function test_a_plain_form_post_gets_the_refusal_as_a_flash_message(): void
    {
        $payment = $this->pendingMoneyPayment();
        $this->markMoneyPayments([$payment->id], '2026-12-05')->assertJson(['status' => true]);

        $second = $this->from('/')->post(route('payable.cheque.mark.as.paid', ['company' => $this->company->id]), [
            'cheques' => (string) $payment->id,
            'actual_payment_date' => '2026-12-08',
        ]);

        $this->assertPaidOn($payment->fresh(), '2026-12-05');
        $second->assertSessionHas('fail', __(self::ALREADY_PAID, ['numbers' => $payment->payableCheque->cheque_number]));
    }

    public function test_a_money_payment_cheque_paid_by_another_tab_during_the_batch_keeps_its_date(): void
    {
        $first = $this->pendingMoneyPayment();
        $raced = $this->pendingMoneyPayment();
        $this->payInAnotherTabWhenSaving($first->payableCheque, $raced->payableCheque, '2026-12-04');

        $response = $this->markMoneyPayments([$first->id, $raced->id], '2026-12-08');

        $this->assertPaidOn($first->fresh(), '2026-12-08');
        $this->assertSame('2026-12-04', Carbon::make($raced->payableCheque->fresh()->actual_payment_date)->format('Y-m-d'));
        $this->assertRefused($response, __(self::CHANGED_IN_BATCH, ['number' => $raced->payableCheque->cheque_number, 'count' => 1]));
    }

    public function test_a_cash_expense_cheque_paid_by_another_tab_during_the_batch_keeps_its_date(): void
    {
        $first = $this->pendingCashExpense();
        $raced = $this->pendingCashExpense();
        $this->payInAnotherTabWhenSaving($first->payableCheque, $raced->payableCheque, '2026-12-04');

        $response = $this->markCashExpenses([$first->id, $raced->id], '2026-12-08');

        $this->assertPaidOn($first->fresh(), '2026-12-08');
        $this->assertSame('2026-12-04', Carbon::make($raced->payableCheque->fresh()->actual_payment_date)->format('Y-m-d'));
        $this->assertRefused($response, __(self::CHANGED_IN_BATCH, ['number' => $raced->payableCheque->cheque_number, 'count' => 1]));
    }

    public function test_paid_refuses_another_companys_cheques_without_naming_them(): void
    {
        [$otherPaidPayment, $otherPendingPayment, $otherPaidExpense, $otherPendingExpense] = $this->asAnotherCompany(function () {
            $paidPayment = $this->pendingMoneyPayment();
            $paidPayment->payableCheque->update(['status' => PayableCheque::PAID]);
            $paidExpense = $this->pendingCashExpense();
            $paidExpense->payableCheque->update(['status' => PayableCheque::PAID]);

            return [$paidPayment, $this->pendingMoneyPayment(), $paidExpense, $this->pendingCashExpense()];
        });

        $first = $this->markMoneyPayments([$otherPaidPayment->id], '2026-12-08');
        $first->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));
        $this->assertStringNotContainsString($otherPaidPayment->payableCheque->cheque_number, $first->getContent());
        $second = $this->markCashExpenses([$otherPaidExpense->id], '2026-12-08');
        $second->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));
        $this->assertStringNotContainsString($otherPaidExpense->payableCheque->cheque_number, $second->getContent());
        $this->markMoneyPayments([$otherPendingPayment->id], '2026-12-08')->assertStatus(422);
        $this->markCashExpenses([$otherPendingExpense->id], '2026-12-08')->assertStatus(422);

        $this->assertTrue($otherPendingPayment->fresh()->payableCheque->isPending());
        $this->assertTrue($otherPendingExpense->fresh()->payableCheque->isPending());
    }

    public function test_paid_refuses_a_batch_that_mixes_in_another_companys_cheque(): void
    {
        $mine = $this->pendingMoneyPayment();
        $other = $this->asAnotherCompany(fn () => $this->pendingMoneyPayment());

        $this->markMoneyPayments([$mine->id, $other->id], '2026-12-08')->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));

        $this->assertTrue($mine->fresh()->payableCheque->isPending());
        $this->assertTrue($other->fresh()->payableCheque->isPending());
    }

    public function test_a_batch_of_ids_that_do_not_exist_is_refused_without_a_server_error(): void
    {
        $this->markMoneyPayments([999999991], '2026-12-08')->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));
        $this->markCashExpenses([999999992], '2026-12-08')->assertStatus(422)->assertJsonPath('errors.cheques.0', __(self::NOT_OURS));
    }

    private function assertRefused(TestResponse $response, string $message): void
    {
        $response->assertJson(['status' => false, 'msg' => $message]);
        $this->assertNotEmpty($response->json('pageLink'), 'the modal goes to res.pageLink after the message');
    }

    /** Another tab marks $raced paid on $date while this request saves $first. */
    private function payInAnotherTabWhenSaving(PayableCheque $first, PayableCheque $raced, string $date): void
    {
        PayableCheque::updated(function (PayableCheque $cheque) use ($first, $raced, $date) {
            if ((int) $cheque->id === (int) $first->id) {
                DB::table('payable_cheques')->where('id', $raced->id)->update(['status' => PayableCheque::PAID, 'actual_payment_date' => $date]);
            }
        });
    }

    /** Builds records in another company (with its own bank and balance), then comes back. */
    private function asAnotherCompany(callable $build)
    {
        [$company, $bankId, $account] = [$this->company, $this->bankId, $this->account];
        $this->buildCompany(withOdoo: false);
        $this->openingBalance();
        try {
            return $build();
        } finally {
            [$this->company, $this->bankId, $this->account] = [$company, $bankId, $account];
        }
    }

    private function openingBalance(): void
    {
        DB::table('current_account_bank_statements')->insert([
            'financial_institution_account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'date' => '2026-11-01',
            'full_date' => '2026-11-01 00:00:00',
            'is_beginning_balance' => 1,
            'beginning_balance' => 0,
            'debit' => 10000,
            'end_balance' => 10000,
        ]);
    }

    /** @param  MoneyPayment|CashExpense  $model */
    private function assertPaidOn($model, string $date): void
    {
        $this->assertTrue($model->payableCheque->isPaid());
        $this->assertSame($date, Carbon::make($model->payableCheque->actual_payment_date)->format('Y-m-d'));
        $this->assertSame($date, Carbon::make($model->getCurrentStatement()->date)->format('Y-m-d'));
    }

    private function markMoneyPayments(array $ids, string $date): TestResponse
    {
        return $this->from('/')->post(route('payable.cheque.mark.as.paid', ['company' => $this->company->id]), [
            'cheques' => implode(',', $ids),
            'actual_payment_date' => $date,
        ], $this->ajax());
    }

    private function markCashExpenses(array $ids, string $date): TestResponse
    {
        return $this->from('/')->post(route('cash.expense.payable.cheque.mark.as.paid', ['company' => $this->company->id]), [
            'cheques' => implode(',', $ids),
            'actual_payment_date' => $date,
        ], $this->ajax());
    }

    private function ajax(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json, text/javascript, */*; q=0.01'];
    }

    private function pendingMoneyPayment(): MoneyPayment
    {
        $moneyPayment = MoneyPayment::create([
            'type' => MoneyPayment::PAYABLE_CHEQUE,
            'money_type' => 'money-payment',
            'partner_id' => $this->partnerId,
            'paid_amount' => 100,
            'amount_in_invoice_currency' => 100,
            'currency' => 'EGP',
            'payment_currency' => 'EGP',
            'delivery_date' => '2026-12-01',
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'exchange_rate' => 1,
        ]);
        $moneyPayment->payableCheque()->create($this->chequeRow());
        $this->writeChequeStatement($moneyPayment->fresh());

        return $moneyPayment->fresh(['payableCheque']);
    }

    private function pendingCashExpense(): CashExpense
    {
        $cashExpense = CashExpense::create([
            'type' => CashExpense::PAYABLE_CHEQUE,
            'payment_date' => '2026-12-01',
            'paid_amount' => 100,
            'amount_in_invoice_currency' => 100,
            'currency' => 'EGP',
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'exchange_rate' => 1,
        ]);
        $cashExpense->payableCheque()->create($this->chequeRow());
        $this->writeChequeStatement($cashExpense->fresh());

        return $cashExpense->fresh(['payableCheque']);
    }

    private function chequeRow(): array
    {
        return [
            'status' => PayableCheque::PENDING,
            'cheque_number' => 'PT-'.substr(uniqid(), -6),
            'delivery_bank_id' => $this->bankId,
            'due_date' => '2026-12-03',
            'actual_payment_date' => '2026-12-03',
            'delivery_date' => '2026-12-01',
            'company_id' => $this->company->id,
            'account_type' => 27,
            'account_number' => $this->account->account_number,
        ];
    }

    /** @param  MoneyPayment|CashExpense  $model */
    private function writeChequeStatement($model): void
    {
        $model->handleCreditStatement(
            $this->company->id,
            $this->bankId,
            AccountType::find(27),
            $this->account->account_number,
            $model instanceof CashExpense ? CashExpense::PAYABLE_CHEQUE : MoneyPayment::PAYABLE_CHEQUE,
            '2026-12-03',
            100,
            null,
            'EGP'
        );
    }
}
