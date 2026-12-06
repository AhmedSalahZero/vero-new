<?php

namespace App\Support\BankStatements;

/**
 * Month-end interest row types used by current-account and overdraft same-day ordering.
 * Only INTEREST_TYPES is needed here for ranking / nextFullDate; the rest of CashVero's
 * placeholder-constraint helpers are not part of the statement-ordering port.
 */
class GeneratedMonthEndInterestRows
{
    public const INTEREST_TYPES = ['end_of_month', 'end_of_month_final'];

    /**
     * The interest_type an overdraft month-end row takes after the treasurer edits it with the pencil.
     * A current account keeps its own rule (CurrentAccountBankStatement::handleFullDateAfterDateEdit).
     *
     * - "final" not asked (the old page's box unticked): the trigger works the row out again.
     * - "final" asked and the amount changed: the typed figure stays, the trigger skips the row.
     * - "final" asked and the amount is the one already stored (only the date moved): the row
     *   keeps the type it had. User decision 2026-12-06.
     */
    public static function typeAfterEdit(string $currentType, bool $finalAsked, $storedDebit, $storedCredit, $debit, $credit): string
    {
        if (! $finalAsked) {
            return 'end_of_month';
        }

        $amountChanged = round((float) $storedDebit, 2) !== round((float) $debit, 2)
            || round((float) $storedCredit, 2) !== round((float) $credit, 2);

        return $amountChanged ? 'end_of_month_final' : $currentType;
    }
}
