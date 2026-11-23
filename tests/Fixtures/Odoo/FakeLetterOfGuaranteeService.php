<?php

namespace Tests\Fixtures\Odoo;

use App\Models\Company;
use App\Models\User;
use App\Services\Api\LetterOfGuaranteeService;
use RuntimeException;

/**
 * * بديل لـ LetterOfGuaranteeService في التستات : مابيكلمش أودو خالص ،
 * * بيسجّل كل create و unlink و بيرجّع أرقام قيود متسلسلة
 */
class FakeLetterOfGuaranteeService extends LetterOfGuaranteeService
{
    /** @var list<array{date: string, amount: float, ref: string}> */
    public array $created = [];

    /** @var list<int> */
    public array $unlinked = [];

    /** @var list<string> كل create و unlink بالترتيب ، زي 'create:900001' و 'unlink:700' */
    public array $calls = [];

    public bool $failOnCreate = false;

    public bool $failOnUnlink = false;

    /** @var list<int> مسح القيود دي بس هو اللي يفشل */
    public array $failUnlinkFor = [];

    private int $nextJournalEntryId = 900000;

    public function __construct(?Company $company = null, ?User $user = null)
    {
        // من غير اتصال بأودو
    }

    public function createLgIssuanceCashCover(string $date, float $amount, int $journalId, int $odooCurrencyId, int $lgDebitOdooAccountId, int $lgCreditOdooAccountId, int $odooPartnerId, string $ref, string $message, array $analytic_distribution, ?float $amountInMainFunctionalCurrency = null)
    {
        if ($this->failOnCreate) {
            throw new RuntimeException('Fake Odoo create failure');
        }

        $journalEntryId = ++$this->nextJournalEntryId;
        $this->calls[] = 'create:'.$journalEntryId;
        $this->created[] = ['date' => $date, 'amount' => $amount, 'ref' => $ref, 'journal_entry_id' => $journalEntryId];

        return [
            'account_bank_statement_line_id' => $journalEntryId + 500000,
            'journal_entry_id' => $journalEntryId,
            'reference' => 'FAKE/'.$journalEntryId.' ('.$ref.')',
        ];
    }

    public function unlink(int $journalEntryId)
    {
        if ($this->failOnUnlink || in_array($journalEntryId, $this->failUnlinkFor, true)) {
            throw new RuntimeException('Fake Odoo unlink failure');
        }

        $this->calls[] = 'unlink:'.$journalEntryId;
        $this->unlinked[] = $journalEntryId;
    }

    /**
     * @return list<float>
     */
    public function createdAmounts(): array
    {
        return array_map(fn (array $entry) => $entry['amount'], $this->created);
    }

    public function lastCreatedJournalEntryId(): ?int
    {
        $last = end($this->created);

        return $last ? $last['journal_entry_id'] : null;
    }
}
