<?php

namespace App\Http\Requests;

use App\Models\MoneyPayment;
use App\Rules\AmountCanNotBeGreaterThanEndBalanceAtPaymentDate;
use App\Rules\DateMustBeGreaterThanOrEqualDate;
use Illuminate\Foundation\Http\FormRequest;

class MarkChequeAsPaidRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }


    public function rules()
    {
		$isCashExpense = Request()->route()->getName() == 'cash.expense.payable.cheque.mark.as.paid' ;
		$modelName = $isCashExpense ? 'App\Models\CashExpense' : 'App\Models\MoneyPayment';
		$tableName = $isCashExpense ? 'cash_expenses' : 'money_payments';
		$foreignId = $isCashExpense ? 'cash_expense_id' : 'money_payment_id';
		
		$ids = Request()->get('cheques');
		$ids = is_array($ids) ? $ids :  explode(',',(string) $ids);
		/**
		 * * الشيكات لازم تكون كلها تبع الشركة اللي في العنوان . رقم من شركة تانية كان
		 * * بيتعلّم مدفوع ، و رقم مش موجود كان بيوقّع الصفحة (getAmount على null)
		 */
		$company = $this->route('company');
		$companyId = $company instanceof \App\Models\Company ? (int) $company->id : (int) $company;
		$ids = array_values(array_filter(array_map('intval', $ids)));
		$allOwn = $ids !== [] && $modelName::whereIn('id', $ids)->where('company_id', $companyId)->count() === count(array_unique($ids));
		$row = ! $allOwn ? null : $modelName::whereIn($tableName.'.id',$ids)
		->join('payable_cheques','payable_cheques.'.$foreignId,'=',$tableName.'.id')->orderByDesc('due_date')
		->selectRaw($tableName.'.*,payable_cheques.'.$foreignId.',payable_cheques.due_date')
		->first() ;
		$dueDate = data_get($row, 'due_date');

		if (! $row) {
			// المودال بيعرض responseJSON.errors في الـ Swal
			return [
				'cheques' => [function ($attribute, $value, $fail) {
					$fail(__('Some of the selected cheques were not found. Refresh the page and select them again.'));
				}],
			];
		}
		
        return [
			'actual_payment_date'=>['required',new DateMustBeGreaterThanOrEqualDate(null,$dueDate,__('Payment Date Must Be Greater Than Or Equal Cheque Due Date'))],
			'amount_can_not_be_greater_than_end_balance_at_payment_date'=>new AmountCanNotBeGreaterThanEndBalanceAtPaymentDate('ACTUAL_PAYMENT_DATE',$row->getAmount(),$row->company,$row->getAccountTypeId(),$row->getAccountNumber(),$row->getFinancialInstitutionId(),$this->actual_payment_date,null),
        ];
    }
}
