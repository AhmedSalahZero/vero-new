<?php

namespace App\Http\Controllers\NonBankingServices;

use App\Http\Controllers\Controller;
use App\Http\Requests\NonBankingServices\StoreLeasingRevenueStreamRequest;
use App\Models\Company;
use App\Models\NonBankingService\LeasingRevenueStreamBreakdown;
use App\Models\NonBankingService\Study;
use App\Traits\NonBankingService;
use Illuminate\Http\Request;

class LeasingController extends Controller
{
    use NonBankingService ;
    public function create(Company $company, Request $request, Study $study)
    {
		// Study::sumTwoIncomeStatements();
        return view('non_banking_services.leasing-revenue-stream-breakdown.form', $this->getViewVars($company, $study));
    }
	public function getOldData(Company $company , Request $request , Study $study)
	{
		$yearsWithItsMonths =  $study->getOperationDurationPerYearFromIndexes() ;
		$lastMonthIndexInEachYear = getLastMonthIndexInEachYear($yearsWithItsMonths); 
        $yearOrMonthsIndexes = $study->getYearOrMonthIndexes();
		$hasEnteredRevenueStreamBreakdown = $study->leasingRevenueStreamBreakdown->count();
		$leasingCategoriesFormatted = $company->getLeasingCategoriesFormattedForSelect();
		$leasingRevenueCategories = $study->leasingRevenueStreamBreakdown;
		$leasingRevenueStreamBreakdown = [];
		foreach(count($leasingRevenueCategories) ? $leasingRevenueCategories : [null] as $revenueStreamItem){
			$leasingRevenueStreamBreakdown[] = LeasingRevenueStreamBreakdown::getRow($revenueStreamItem,$study);
		}
		$loanAmountsPerRevenueStreamBreakdown = [];
		$subNames = [];
		foreach($leasingRevenueCategories as $currentLeasingRevenueStreamBreakdown){
			$subNames[$currentLeasingRevenueStreamBreakdown->id] = $currentLeasingRevenueStreamBreakdown->getReviewForTable();
			foreach($yearOrMonthsIndexes as $dateAsIndex => $dateFormatted){
				$loanAmountsPerRevenueStreamBreakdown[$currentLeasingRevenueStreamBreakdown->id][$dateAsIndex] = $currentLeasingRevenueStreamBreakdown->getLoanAmountAtYearOrMonthIndex($dateAsIndex);
			}
		}
		$eclRates = [];
		$adminFeesRates = [];
		$equityFundingRates = [];
		$equityFundingValues = [];
		$newLoansFundingRates = [];
		$newLoanFundingValues = [];
		$eclAndNewPortfolioFundingRate = $study->getEclAndNewPortfolioFundingRatesForStreamType(Study::LEASING) ;
		foreach($yearOrMonthsIndexes as $dateAsIndex => $dateFormatted ){
			$adminFeesRates[$dateAsIndex]=$eclAndNewPortfolioFundingRate ? $eclAndNewPortfolioFundingRate->getAdminFeesRatesAtYearOrMonthIndex($dateAsIndex) : 0;
			$eclRates[$dateAsIndex] = $eclAndNewPortfolioFundingRate ? $eclAndNewPortfolioFundingRate->getEclRatesAtYearOrMonthIndex($dateAsIndex) : 0;
			$equityFundingRates[$dateAsIndex] = $eclAndNewPortfolioFundingRate ? $eclAndNewPortfolioFundingRate->getEquityFundingRatesAtYearOrMonthIndex($dateAsIndex):0;
			$newLoansFundingRates[$dateAsIndex] = $eclAndNewPortfolioFundingRate ? $eclAndNewPortfolioFundingRate->getNewLoansFundingRatesAtYearOrMonthIndex($dateAsIndex):0;
			$newLoanFundingValues[$dateAsIndex] = $eclAndNewPortfolioFundingRate ? $eclAndNewPortfolioFundingRate->getNewLoansFundingValuesAtYearOrMonthIndex($dateAsIndex):0;
		}
		
		return [
			'submitUrl'=>route('store.leasing.revenue.stream.breakdown',['company'=>$company->id,'study'=>$study->id]),
			'dates'=>(object)$yearOrMonthsIndexes,
			'lastMonthIndexInEachYear'=>$lastMonthIndexInEachYear,
			'hasEnteredRevenueStreamBreakdown'=>$hasEnteredRevenueStreamBreakdown,
			'model'=>[
				'rows_version'=>$this->getRowsVersion($study),
				'leasingRevenueStreamBreakdown'=>[
					'sub_items'=>$leasingRevenueStreamBreakdown,
					'empty_row'=>LeasingRevenueStreamBreakdown::getRow(null,$study)
				],
				'loan_amounts'=>[
					'names'=>$subNames,
					'sub_items'=>$loanAmountsPerRevenueStreamBreakdown,
				],
				'admin_fees_rates'=> $adminFeesRates,
				'ecl_rates'=>$eclRates,
				'equity_funding_rates'=>$equityFundingRates,
				'equity_funding_values'=>$equityFundingValues,
				'new_loans_funding_rates'=>$newLoansFundingRates,
				'new_loans_funding_values'=>$newLoanFundingValues
				],
			'selectOptions'=>[
				'leasingCategories'=>$leasingCategoriesFormatted
			]
		];
	
	}
    protected function getViewVars(Company $company, Study $study)
    {
        return [
            'company'=>$company ,
            'study'=>$study,
            'model'=>$study ,
            'title'=>__('Leasing Revenue Stream Breakdown'),
        ];
    }

    public function store(Company $company, StoreLeasingRevenueStreamRequest $request, Study $study)
    {
		return $study->saveAllOrNothing(fn () => $this->saveRowsAndAmounts($company, $request, $study));
    }

	/**
	 * Every save button saves the rows, then their amounts, then the calculation: the page always sends both tables.
	 */
	protected function saveRowsAndAmounts(Company $company, StoreLeasingRevenueStreamRequest $request, Study $study)
	{
		abort_if($request->input('rows_version') !== $this->getRowsVersion($study), 422, __('The leasing data changed after you opened this page, so nothing was saved. Please refresh the page and enter your changes again.'));

		$isTopSave = $request->get('submit_button') === 'save-categories';
		$hadRows = $study->leasingRevenueStreamBreakdown->isNotEmpty();
		$rows = $request->input('leasingRevenueStreamBreakdown.sub_items', []);
		if(!$isTopSave){
			$rows = array_values(array_filter($rows, fn ($row) => !$this->isUntouchedRow($row, $study)));
		}
		foreach($rows as $row){
			abort_if(empty($row['category_id']), 422, __('Please Choose Leasing Category'));
		}
		// the rows can be entered before the general assumptions, and the first rows have no amounts to calculate yet
		$calculates = !$isTopSave || ($hadRows && $study->generalAndReserveAssumption);
		abort_if($calculates && !$study->generalAndReserveAssumption, 422, __('Please fill in the General Assumptions first.'));
		$hasNewRows = collect($rows)->contains(fn ($row) => ($row['id'] ?? 0) <= 0);

		if(count($rows)){
			$request->merge(['leasingRevenueStreamBreakdown'=>['sub_items'=>$rows]]);
			$study->storeRepeaterRelations($request, ['leasingRevenueStreamBreakdown'], $company);
		}else{
			// storeRepeaterRelations reads an empty list as one empty row
			$study->leasingRevenueStreamBreakdown()->delete();
			$study->refresh();
		}

		$loanAmounts = $request->input('loan_amounts.sub_items', []);
		$noAmounts = array_fill_keys(array_keys($study->getYearOrMonthIndexes()), 0);
		$study->leasingRevenueStreamBreakdown->each(fn ($row) => $row->update([
			'loan_amounts'=>$loanAmounts[$row->id] ?? $row->loan_amounts ?? $noAmounts
		]));
		$study->update([
			'leasing_growth_rates'=>$request->get('growth_rate')
		]);

		if($calculates){
			$study->storeFixedLoans($request,Study::LEASING, 'leasingRevenueStreamBreakdown');
			$study->updateExpensesPercentageAndCostPerUnitsOfSales();
		}

		// a new row has no amounts yet, so the user stays on the page to enter them
		$staysOnPage = $hasNewRows || in_array($request->get('submit_button'), ['save', 'save-categories'], true);
		return response()->json([
			'redirectTo'=>$staysOnPage
				? route('create.leasing.revenue.stream.breakdown',['company'=>$company->id,'study'=>$study->id])
				: $study->getRevenueRoute(Study::DIRECT_FACTORING)
		]);
	}

	/**
	 * A fingerprint of the rows and amounts the page was opened with. Not updated_at: every calculation changes it.
	 */
	protected function getRowsVersion(Study $study):string
	{
		return md5((string) json_encode($study->leasingRevenueStreamBreakdown->sortBy('id')->values()->map(
			fn (LeasingRevenueStreamBreakdown $row) => [LeasingRevenueStreamBreakdown::getRow($row,$study), $row->loan_amounts]
		)));
	}

	/**
	 * The page adds an empty row by itself when the study has none.
	 */
	protected function isUntouchedRow(array $row, Study $study):bool
	{
		$emptyRow = array_merge(LeasingRevenueStreamBreakdown::getRow(null,$study),['step_up'=>0,'step_down'=>0]);
		unset($emptyRow['step_rate']);
		return collect($emptyRow)->every(fn ($value, $field) => ($row[$field] ?? '') == $value);
	}
}
