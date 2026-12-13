<?php

namespace App\Http\Controllers\NonBankingServices;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAllBranchesMicrofinanceRequest;
use App\Http\Requests\StoreConsumerfinanceRequest;
use App\Http\Requests\StoreNewBranchesMicrofinanceRequest;
use App\Models\Company;
use App\Models\NonBankingService\EclAndNewPortfolioFundingRate;
use App\Models\NonBankingService\ExistingBranch;
use App\Models\NonBankingService\Study;
use App\ReadyFunctions\ConvertFlatRateToDecreasingRate;
use App\Traits\NonBankingService;
use Arr;
use Illuminate\Http\Request;

class ConsumerFinanceController extends Controller
{
    use NonBankingService ;
	
		
    public function create(Company $company, Request $request, Study $study )
    {
        return view('non_banking_services.consumer-finance.form', $this->getViewVars($company, $study));
    }
    protected function getViewVars(Company $company, Study $study )
    {
        $yearsWithItsMonths =  $study->getOperationDurationPerYearFromIndexes() ;
        $yearOrMonthsIndexes = $study->getYearOrMonthIndexes();
        $isYearsStudy = !$study->isMonthlyStudy();
		$studyMonthsForViews =array_flip($study->getOperationDatesAsDateAndDateAsIndexToStudyEndDate()) ;
		$dateIndexWithDate = $study->getDateIndexWithDate();
		 $eclAndNewPortfolioFundingRate = $study->getEclAndNewPortfolioFundingRatesForStreamType(Study::CONSUMER_FINANCE);
		$title =  __('Consumer Finance'); 
        return [
			'dateIndexWithDate'=>$dateIndexWithDate,
			'eclAndNewPortfolioFundingRate'=>$eclAndNewPortfolioFundingRate, 
            'company'=>$company ,
            'model'=>$study ,
			'study'=>$study,
			'products'=>$company->activeConsumerfinanceProducts,
            'title'=>$title,
            'storeRoute'=>route('store.consumer.finance', ['company'=>$company->id , 'study'=>$study->id]),
            'yearsWithItsMonths' =>$yearsWithItsMonths,
            'yearOrMonthsIndexes'=>$yearOrMonthsIndexes,
            'isYearsStudy'=>$isYearsStudy,
			'studyMonthsForViews'=>$studyMonthsForViews,
		    'financialYearEndMonthNumber'=>$study->getFinancialYearEndMonthNumber(),
        ];
    }
	public function getDecreaseRateBasedOnFlatRate(Company $company,Request $request,Study $study)
	{
		$flatRate = $request->get('flatRate',0) ;
		$tenor = $request->get('tenor',0) ;
		$decreaseRate = (new ConvertFlatRateToDecreasingRate())->excel_rate($flatRate,$tenor);
		$decreaseRate = number_format($decreaseRate , 4) . ' %';
		return response()->json([
			'status'=>true ,
			'decreaseRate'=>$decreaseRate
		]);
	}

    public function store(Company $company, StoreConsumerfinanceRequest $request, Study $study  )
    {

		$request->merge(['new_loans_funding_rates'=>array_replace((array) $request->input('new_loans_funding_rates', []), EclAndNewPortfolioFundingRate::borrowingRates((array) $request->input('equity_funding_rates', [])))]);
		$study->storeRepeaterRelations($request,['consumerfinanceProductSalesProjects'],$company);
		$study->storeProductsAdminFeesAndFunding($request, Study::CONSUMER_FINANCE);
		$study->calculateConsumerfinanceLoans();
   
	   $study->updateExpensesPercentageAndCostPerUnitsOfSales();
	   
	   
		return response()->json([
                'redirectTo'=>$study->getRevenueRoute(Study::SECURITIZATION)
            ]);
    }
	
}
