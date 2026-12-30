<?php

declare(strict_types=1);

namespace App\Http\Requests\WalletDetails;

use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Throwable;

class StoreWalletDetailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'wallet' => ['required', 'integer', 'min:1'],
            'wallet_user_id' => ['required', 'integer', 'min:1'],
            'type' => [
                'required',
                'integer',
                Rule::in(WalletDetailType::values()),
            ],
            'symbol_operation_type_id' => [
                'required',
                'integer',
                Rule::in(SymbolOperationType::values()),
            ],
            'title' => ['required', 'string', 'max:255'],
            // 上限 12 位數，避免超出欄位 decimal(19,4) 的範圍
            'value' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'select_all' => ['required', 'boolean'],
            'is_personal' => ['sometimes', 'boolean'],
            'payment_wallet_user_id' => ['nullable', 'integer', 'min:1'],
            'users' => ['sometimes', 'array'],
            'users.*' => ['integer', 'min:1'],
            'splits' => ['sometimes', 'array'],
            'splits.*.user_id' => ['required_with:splits', 'integer', 'min:1'],
            'splits.*.value' => ['required_with:splits', 'numeric', 'min:0', 'max:999999999999'],
            'unit' => ['sometimes', 'string', 'size:3'],
            // wallet_details.rates 為 decimal(24,12)；超出整數位上限要擋成 422，不可讓 DB 拋 22003 變 500
            'rates' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'date' => ['sometimes', 'date'],
            // wallet_details.note 為 varchar(64)；超長要在驗證層擋成 422，不可讓 DB 拋 22001 變 500
            'note' => ['nullable', 'string', 'max:64'],
            'category_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.max' => '備註最多 64 字',
            'value.max' => '金額最多 999999999999（12 位數）',
            'splits.*.value.max' => '分攤金額最多 999999999999（12 位數）',
        ];
    }

    protected function prepareForValidation(): void
    {
        /** @var int $walletId */
        $walletId = (int) $this->route('wallet');

        /** @var array<string, mixed> $walletUser */
        $walletUser = (array) data_get($this->input('wallet_user', []), (string) $walletId, []);

        $normalizedDate = (string) ($this->input('date') ?: now((string) config('app.business_timezone'))->toDateString());
        try {
            $normalizedDate = Carbon::parse($normalizedDate)->toDateString();
        } catch (Throwable) {
            $normalizedDate = now((string) config('app.business_timezone'))->toDateString();
        }

        $this->merge([
            'wallet' => $walletId,
            // 建立者一律取自 middleware 驗證過的帳本成員，忽略 client 自帶的 wallet_user_id
            'wallet_user_id' => (int) data_get($walletUser, 'id', 0),
            'is_personal' => (bool) $this->input('is_personal', false),
            'select_all' => (bool) $this->input('select_all', false),
            'date' => $normalizedDate,
            'unit' => (string) $this->input('unit', 'TWD'),
            'splits' => (array) $this->input('splits', []),
            'users' => (array) $this->input('users', []),
        ]);
    }
}
