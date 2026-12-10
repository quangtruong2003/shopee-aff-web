<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\WalletService;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WalletController extends Controller
{
    public function index(Request $request, WalletService $walletService): View
    {
        $user = $request->user();
        $tabInput = $request->query('tab');
        $tab = is_string($tabInput) ? strtolower($tabInput) : 'ledger';
        if (! in_array($tab, ['ledger', 'withdrawals'], true)) {
            $tab = 'ledger';
        }

        $history = $tab === 'withdrawals'
            ? ['withdrawals' => $user->withdrawals()->latest('id')->paginate(10, ['*'], 'withdrawal_page')->appends(['tab' => $tab])]
            : ['transactions' => $user->walletTransactions()->latest('id')->paginate(10, ['*'], 'ledger_page')->appends(['tab' => $tab])];
        $data = ['activeTab' => $tab, ...$history];

        if ($request->boolean('partial') || $request->ajax()) {
            return view('wallet._history', $data);
        }

        return view('wallet.index', [
            ...$data,
            'appSetting' => AppSetting::current(),
            'user' => $user,
            'eligibility' => $walletService->getWithdrawalEligibility($user),
            'banks' => VietnamBanks::all(),
        ]);
    }

    public function storeWithdrawal(Request $request, WalletService $walletService): RedirectResponse
    {
        $validated = $request->validate([
            'amount_vnd' => ['required', 'integer', 'min:1000'],
            'bank_code' => ['required', 'string', Rule::in(array_keys(VietnamBanks::all()))],
            'bank_account_number' => ['required', 'string', 'min:4', 'max:40'],
            'bank_account_name' => ['required', 'string', 'min:2', 'max:120'],
            'save_bank_info' => ['nullable', 'boolean'],
        ], [
            'amount_vnd.required' => 'Vui lòng nhập số tiền muốn rút.',
            'amount_vnd.integer' => 'Số tiền rút phải là số nguyên (VNĐ).',
            'amount_vnd.min' => 'Số tiền rút không hợp lệ.',
            'bank_code.required' => 'Vui lòng chọn ngân hàng nhận tiền.',
            'bank_code.in' => 'Ngân hàng đã chọn không nằm trong danh sách VietQR được hỗ trợ.',
            'bank_account_number.required' => 'Vui lòng nhập số tài khoản ngân hàng.',
            'bank_account_number.min' => 'Số tài khoản ngân hàng cần tối thiểu 4 ký tự.',
            'bank_account_name.required' => 'Vui lòng nhập tên chủ tài khoản ngân hàng.',
        ]);

        $user = $request->user();
        $normalizedAccountNo = VietnamBanks::normalizeAccountNumber($validated['bank_account_number']);
        $normalizedAccountName = VietnamBanks::normalizeAccountName($validated['bank_account_name']);

        try {
            $withdrawal = $walletService->createWithdrawal(
                user: $user,
                amountVnd: (int) $validated['amount_vnd'],
                bankCode: $validated['bank_code'],
                bankAccountNumber: $normalizedAccountNo,
                bankAccountName: $normalizedAccountName,
            );
        } catch (DomainException $e) {
            return back()
                ->withErrors(['amount_vnd' => $e->getMessage()])
                ->with('error', $e->getMessage())
                ->withInput();
        }

        // Save/sync bank info to user profile only when explicitly opted-in (or if user had none yet).
        if ($request->boolean('save_bank_info') || ! $user->hasBankInfo()) {
            $user->update([
                'bank_code' => $withdrawal->bank_code,
                'bank_account_number' => $withdrawal->bank_account_number,
                'bank_account_name' => $withdrawal->bank_account_name,
            ]);
        }

        return redirect()
            ->route('wallet.index', ['tab' => 'withdrawals'])
            ->with('success', "Đã tạo lệnh rút tiền mã {$withdrawal->transfer_code}! Admin sẽ đối chiếu và chuyển khoản sớm.");
    }
}
