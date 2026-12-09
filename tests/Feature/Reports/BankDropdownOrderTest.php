<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\FinancialInstitutionController;
use App\Http\Controllers\MoneyReceivedController;
use App\Models\Bank;
use App\Models\Company;
use App\Models\CompanySystem;
use App\Models\FinancialInstitution;
use App\Models\MoneyReceived;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bank dropdowns list the banks A to Z by the name the user sees.
 *
 * The company adds QNB first, then Arab Bank, then Banque Misr, so the id
 * order is not the name order. Every row is rolled back.
 */
class BankDropdownOrderTest extends TestCase
{
    use DatabaseTransactions;

    private const SORTED = ['AAA Test Arab Bank', 'AAB Test Banque Misr', 'AAC Test QNB'];

    private Company $company;

    /** @var array<int, Bank> in the order they were added */
    private array $banks = [];

    /** @var array<int, int> financial_institutions.id in the order they were added */
    private array $institutionIds = [];

    protected function setUpTraits()
    {
        config(['database.connections.mysql.database' => env('SMOKE_DB', 'cashvero_test')]);
        DB::purge('mysql');

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection('mysql')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Test database not reachable: '.$e->getMessage());
        }

        $this->company = Company::create(['name' => ['en' => 'Bank Order Co', 'ar' => 'Bank Order Co']]);
        CompanySystem::create(['company_id' => $this->company->id, 'system_name' => CASH_VERO]);
        $this->company = $this->company->fresh('systems');

        foreach (['AAC Test QNB', 'AAA Test Arab Bank', 'AAB Test Banque Misr'] as $name) {
            $bank = Bank::create(['name_en' => $name, 'name_ar' => $name, 'view_name' => $name]);
            $this->banks[] = $bank;
            $this->institutionIds[] = (int) DB::table('financial_institutions')->insertGetId([
                'company_id' => $this->company->id,
                'type' => FinancialInstitution::BANK,
                'bank_id' => $bank->id,
                'created_at' => now(),
                'updated_at' => now(),
                'updated_by' => 0,
            ]);
        }

        /** @var User $user */
        $user = User::create([
            'name' => 'Bank Order '.uniqid(),
            'email' => 'bank-order-'.uniqid().'@example.test',
            'password' => bcrypt('secret-for-tests'),
            'company_id' => $this->company->id,
        ]);
        $user->companies()->attach($this->company->id);
        app()->forgetInstance(Company::class);
        $this->actingAs($user);
    }

    /** Only this test's banks, so the banks already in the database do not matter. */
    private function ours(iterable $names): array
    {
        return array_values(array_filter(collect($names)->values()->all(), fn ($name) => in_array($name, self::SORTED, true)));
    }

    public function test_company_banks_scope_sorts_by_the_shown_name(): void
    {
        $names = FinancialInstitution::onlyForCompany($this->company->id)->onlyBanks()->orderByBankName()->get()
            ->map(fn (FinancialInstitution $bank) => $bank->getName());

        $this->assertSame(self::SORTED, $names->all());
    }

    public function test_overdraft_banks_stay_inside_the_company_and_sorted(): void
    {
        $other = Company::create(['name' => ['en' => 'Other Bank Order Co', 'ar' => 'Other Bank Order Co']]);
        $otherBank = Bank::create(['name_en' => 'AA0 Other Co Bank', 'name_ar' => 'AA0 Other Co Bank', 'view_name' => 'AA0 Other Co Bank']);
        $otherInstitution = DB::table('financial_institutions')->insertGetId([
            'company_id' => $other->id, 'type' => FinancialInstitution::BANK, 'bank_id' => $otherBank->id,
            'created_at' => now(), 'updated_at' => now(), 'updated_by' => 0,
        ]);
        foreach ([...$this->institutionIds, $otherInstitution] as $id) {
            DB::table('clean_overdrafts')->insert(['company_id' => $id === $otherInstitution ? $other->id : $this->company->id, 'financial_institution_id' => $id]);
        }

        $names = FinancialInstitution::onlyForCompany($this->company->id)->onlyHasOverdrafts()->orderByBankName()->get()
            ->map(fn (FinancialInstitution $bank) => $bank->getName());

        $this->assertSame(self::SORTED, $names->all());
    }

    public function test_money_received_form_sorts_every_bank_list(): void
    {
        $cheque = DB::table('money_received')->insertGetId(['company_id' => $this->company->id, 'type' => 'cheque']);
        foreach ($this->banks as $bank) {
            DB::table('cheques')->insert(['money_received_id' => $cheque, 'company_id' => $this->company->id, 'drawee_bank_id' => $bank->id]);
        }

        $data = app(MoneyReceivedController::class)->create($this->company)->getData();

        $this->assertSame(self::SORTED, $this->ours($data['financialInstitutionBanks']->map->getName()), 'receiving bank');
        $this->assertSame(self::SORTED, $this->ours($data['selectedBanks']), 'drawee bank of the cheque');
        $this->assertSame(self::SORTED, $this->ours($data['banks']), 'add new bank');
    }

    public function test_drawee_banks_used_before_are_sorted(): void
    {
        $cheque = DB::table('money_received')->insertGetId(['company_id' => $this->company->id, 'type' => 'cheque']);
        foreach ($this->banks as $bank) {
            DB::table('cheques')->insert(['money_received_id' => $cheque, 'company_id' => $this->company->id, 'drawee_bank_id' => $bank->id]);
        }

        $banks = MoneyReceived::getDrawlBanksForCurrentCompany($this->company->id);

        $this->assertSame(self::SORTED, $this->ours($banks));
        $this->assertSame($this->banks[1]->id, array_key_first($banks), 'the id stays the key');
    }

    public function test_add_bank_to_company_lists_the_banks_by_name(): void
    {
        DB::table('financial_institutions')->whereIn('id', $this->institutionIds)->delete();

        $data = app(FinancialInstitutionController::class)->create($this->company)->getData();

        $this->assertSame(self::SORTED, $this->ours($data['banks']));
    }
}
