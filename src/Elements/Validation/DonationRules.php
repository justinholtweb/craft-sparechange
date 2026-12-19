<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Validation;

use CraftCms\Cms\Element\Validation\ElementRules;
use Illuminate\Validation\Rule;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use Override;

/**
 * @extends ElementRules<Donation>
 *
 * @property Donation $subject
 */
class DonationRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        $amount = ['integer', 'min:0'];
        $name = ['nullable', 'string', 'max:255'];

        return [
            ...parent::rules(),
            'reference' => ['required'],
            'gateway' => ['required'],
            'currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            'baseCurrency' => ['regex:/^[A-Z]{3}$/'],
            'amount' => $amount,
            'feeAmount' => $amount,
            'totalAmount' => $amount,
            'refundedAmount' => $amount,
            'baseAmount' => $amount,
            'paymentStatus' => [Rule::in(array_map(static fn (DonationStatus $s) => $s->value, DonationStatus::cases()))],
            'email' => ['nullable', 'email', 'max:255'],
            'tributeRecipientEmail' => ['nullable', 'email', 'max:255'],
            'firstName' => $name,
            'lastName' => $name,
            'tributeName' => $name,
            'tributeRecipientName' => $name,
            'comment' => ['nullable', 'string', 'max:2000'],
            'tributeMessage' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
