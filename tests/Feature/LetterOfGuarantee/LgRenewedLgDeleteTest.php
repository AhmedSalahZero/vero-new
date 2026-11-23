<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LgRenewalDateHistory;
use Illuminate\Support\Facades\DB;

/**
 * * (أ) حذف خطاب اتجدد كان بيضرب 500 ومحدش يقدر يمسحه (31 خطاب في الداتا)
 *
 * * حذف الخطاب بيمسح تجديداته واحد ورا التاني. مسح أول واحد بيمسح الأخير
 * * كمان (لما يفضل تاريخ واحد) ، فالتاني مايلاقيش "آخر تاريخ" ويضرب على
 * * $lastHistory->renewal_date
 */
class LgRenewedLgDeleteTest extends LgCommissionTestCase
{
    public function test_a_renewed_lg_can_be_deleted(): void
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
        $this->assertSame(2, LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->count(), 'the original date and the renewal');

        $this->delete(route('delete.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]))->assertRedirect();

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertSame(0, LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->count());
        $this->assertSame(0, $this->commissionRows($lg)->count());
    }
}
