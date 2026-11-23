<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;

/**
 * * (ج) تعديل خطاب من facility اتمسحت : التعديل بيمسح الخطاب جوه
 * * transaction وبعدين بيدوّر على الـ facility. لما مايلاقيهاش كان بيرجّع
 * * رد عادي (مش exception) ، فالـ transaction بتتحفظ والخطاب بيروح نهائي
 * * من غير ما يتعمل غيره
 */
class LgEditWithMissingFacilityTest extends LgCommissionTestCase
{
    private function update(LetterOfGuaranteeIssuance $lg, array $overrides = [])
    {
        return $this->put(route('update.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]), array_merge([
            'category_name' => LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'transaction_name' => 'Edited',
            'partner_id' => $this->partnerId,
            'lg_type' => 'final-lgs',
            'lg_fees_and_commission_account_id' => $this->account->id,
            'issuance_date' => $lg->issuance_date,
            'lg_amount' => 1000000,
            'lg_currency' => 'EGP',
            'lg_commission_amount' => 5000,
            'min_lg_commission_fees' => 0,
            'lg_commission_interval' => 'quarterly',
            'lg_duration_months' => 12,
            'financial_institution_id' => $this->bankId,
            'lg_facility_id' => 999999999,
        ], $overrides), ['Accept' => 'application/json']);
    }

    public function test_editing_an_lg_whose_facility_is_missing_keeps_the_lg(): void
    {
        $lg = $this->makeLg(['issuance_date' => now()->subMonth()->format('Y-m-d'), 'transaction_name' => 'Original', 'commission_fees_journal_entry_id' => 600]);
        $this->storeCommissionRows($lg);
        $rowsBefore = $this->commissionRows($lg)->count();

        $response = $this->update($lg);

        $response->assertJsonFragment(['message' => __('No Available Letter Of Guarantee Facility Found !')]);
        $this->assertNotNull(LetterOfGuaranteeIssuance::find($lg->id), 'the LG must not be deleted');
        $this->assertSame('Original', LetterOfGuaranteeIssuance::find($lg->id)->transaction_name);
        $this->assertSame($rowsBefore, $this->commissionRows($lg)->count());
        $this->assertSame([], $this->odoo->unlinked, 'nothing is removed from Odoo either');
    }
}
