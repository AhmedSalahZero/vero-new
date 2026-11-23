<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LgRenewalDateHistory;
use Illuminate\Support\Facades\DB;

/**
 * * (ب) تعديل أو حذف تجديد في شركة مالهاش Odoo كان بيضرب 500
 *
 * * unlinkRenewalFeesForOddo كان بيعمل خدمة Odoo من غير شرط ، والخدمة
 * * بترمي "Missing company Odoo DB URL/Name" لما الشركة مالهاش Odoo
 */
class LgRenewalWithoutOdooTest extends LgCommissionTestCase
{
    public function test_a_renewal_can_be_edited_and_deleted_in_a_company_without_odoo(): void
    {
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $lg = $this->makeLg([
            'issuance_date' => now()->subMonths(14)->format('Y-m-d'),
            'renewal_date' => now()->subMonths(2)->format('Y-m-d'),
        ]);
        $this->storeCommissionRows($lg);

        $this->post(route('store.letter.of.issuance.renewal.date', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $lg->id]), [
            'renewal_date' => now()->addMonths(10)->format('m/d/Y'),
            'fees_amount' => '0',
            'expiry_date' => now()->subMonths(2)->format('Y-m-d'),
        ])->assertSessionHasNoErrors();
        $renewal = LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->latest('id')->firstOrFail();

        $this->patch(route('update.letter.of.issuance.renewal.date', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $lg->id, 'LgRenewalDateHistory' => $renewal->id]), [
            'renewal_date' => now()->addMonths(13)->format('m/d/Y'),
            'fees_amount' => '0',
            'expiry_date' => now()->subMonths(2)->format('Y-m-d'),
        ])->assertRedirect();
        $this->assertSame(now()->addMonths(13)->format('Y-m-d'), $renewal->fresh()->renewal_date);

        $this->delete(route('delete.letter.of.issuance.renewal.date', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $lg->id, 'LgRenewalDateHistory' => $renewal->id]))->assertRedirect();
        $this->assertNull(LgRenewalDateHistory::find($renewal->id));
        $this->assertNotNull(LetterOfGuaranteeIssuance::find($lg->id));
    }
}
