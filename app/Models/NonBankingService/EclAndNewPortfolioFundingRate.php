<?php
namespace App\Models\NonBankingService;

use App\Models\Traits\Scopes\CompanyScope;
use App\Models\Traits\Scopes\NonBankingServices\BelongsToStudy;
use App\Traits\HasBasicStoreRequest;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $revenue_stream_type leasing,factoring,...etc
 * @property array<array-key, mixed>|null $admin_fees_rates
 * @property array<array-key, mixed>|null $monthly_admin_fees_amounts
 * @property array<array-key, mixed>|null $ecl_rates
 * @property array<array-key, mixed>|null $equity_funding_rates
 * @property array<array-key, mixed>|null $equity_funding_values
 * @property array<array-key, mixed>|null $new_loans_funding_rates
 * @property array<array-key, mixed>|null $new_loans_funding_values
 * @property array<array-key, mixed>|null $monthly_new_loans_funding_values
 * @property array<array-key, mixed>|null $monthly_new_odas_funding_values
 * @property int $study_id
 * @property int $company_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property array<array-key, mixed>|null $monthly_ecl_values
 * @property array<array-key, mixed>|null $accumulated_ecl_values
 * @property-read \App\Models\NonBankingService\Study|null $study
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate onlyCurrentCompany(?int $companyId = null)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereAccumulatedEclValues($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereAdminFeesRates($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereCompanyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereEclRates($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereEquityFundingRates($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereEquityFundingValues($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereMonthlyAdminFeesAmounts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereMonthlyEclValues($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereMonthlyNewLoansFundingValues($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereMonthlyNewOdasFundingValues($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereNewLoansFundingRates($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereNewLoansFundingValues($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereRevenueStreamType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereStudyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\EclAndNewPortfolioFundingRate whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class EclAndNewPortfolioFundingRate extends Model
{
	use HasBasicStoreRequest,CompanyScope,BelongsToStudy ;
	protected $connection= 'non_banking_service';
	protected $table = 'ecl_and_new_portfolio_funding_rates';
	protected $guarded = ['id'];
	protected $casts = [
		'admin_fees_rates'=>'array',
		'monthly_admin_fees_amounts'=>'array',
		'ecl_rates'=>'array',
		'monthly_ecl_values'=>'array',
		'accumulated_ecl_values'=>'array',
		'equity_funding_rates'=>'array',
		'equity_funding_values'=>'array',
		'new_loans_funding_rates'=>'array',
		'new_loans_funding_values'=>'array',
		'monthly_new_loans_funding_values'=>'array',
		'monthly_new_odas_funding_values'=>'array',
	];
	public function getRevenueStreamType():string 
	{
		return $this->revenue_stream_type;
	}
	public function getAdminFeesRatesAtYearOrMonthIndex(int $yearOrMonthIndex)
	{
		return $this->admin_fees_rates[$yearOrMonthIndex]??0;
	}
	public function getMonthlyAdminFeesAmountsAtMonthIndex(int $monthIndex)
	{
		return $this->monthly_admin_fees_amounts[$monthIndex] ?? 0  ; 
	}
	public function getEclRatesAtYearOrMonthIndex(int $yearOrMonthIndex)
	{
		return $this->ecl_rates[$yearOrMonthIndex]??0;
	}
	public function getEquityFundingRatesAtYearOrMonthIndex(int $yearOrMonthAsIndex , $microfinanceFundedBy= null )
	{
		if($microfinanceFundedBy){
			return $this->equity_funding_rates[$microfinanceFundedBy][$yearOrMonthAsIndex]??0;
		}
		return $this->equity_funding_rates[$yearOrMonthAsIndex]??0;
	}
	public function getEquityFundingValuesAtYearOrMonthIndex(int $yearOrMonthIndex,$microfinanceFundedBy= null)
	{
		if($microfinanceFundedBy){
			return $this->equity_funding_values[$microfinanceFundedBy][$yearOrMonthIndex]??0;
		}
		if($this->isDirectFactoring()){
			$total = $this->study->getTotalDirectFactoringNewPortfolioAmountsAtYearOrMonthIndex($yearOrMonthIndex)['sum'];
			$rate = $this->getEquityFundingRatesAtYearOrMonthIndex($yearOrMonthIndex);
			return $total * $rate/100;
		}
		return $this->equity_funding_values[$yearOrMonthIndex]??0;
	}
	public function isDirectFactoring()
	{
		return $this->revenue_stream_type==Study::DIRECT_FACTORING;
	}
	/**
	 * The borrowing rates of the two funding tables (By MTLs and By ODAs), each from its own equity rates. The page sent
	 * the rate of one table for the other, and the overdraft withdrawals were calculated with it.
	 */
	public static function borrowingRates(array $equityRates): array
	{
		return array_map(fn ($rates) => array_map(fn ($rate) => round(100 - (float) $rate, 4), (array) $rates), $equityRates);
	}
	public function getNewLoansFundingRatesAtYearOrMonthIndex(int $yearOrMonthIndex,$microfinanceFundedBy= null)
	{
		return 100-$this->getEquityFundingRatesAtYearOrMonthIndex($yearOrMonthIndex,$microfinanceFundedBy);
		// if($microfinanceFundedBy){
		// 	return $this->new_loans_funding_rates[$microfinanceFundedBy][$yearOrMonthIndex]??0;
		// }
		// return $this->new_loans_funding_rates[$yearOrMonthIndex]??0;
	}
	public function getNewLoansFundingValuesAtYearOrMonthIndex(int $yearOrMonthIndex)
	{
		if($this->isDirectFactoring()){
			$total = $this->study->getTotalDirectFactoringNewPortfolioAmountsAtYearOrMonthIndex($yearOrMonthIndex)['sum'];
			$rate = $this->getNewLoansFundingRatesAtYearOrMonthIndex($yearOrMonthIndex);
			return $total * $rate/100;
		}
		return $this->new_loans_funding_values[$yearOrMonthIndex]??0;
	}
}
