<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Validation;

use Closure;
use CraftCms\Cms\Element\Validation\ElementRules;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donor;
use Override;

use function CraftCms\Cms\t;

/**
 * @extends ElementRules<Donor>
 *
 * @property Donor $subject
 */
class DonorRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'email' => ['nullable', 'email', 'max:255', $this->uniqueEmail(...)],
            'firstName' => ['nullable', 'string', 'max:255'],
            'lastName' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** One donor per normalised email address. */
    private function uniqueEmail(?string $attribute, mixed $value, Closure $fail): void
    {
        $normalized = Donor::normalizeEmail(is_string($value) ? $value : null);

        if ($normalized === null) {
            return;
        }

        $taken = DB::table(Tables::DONORS)
            ->where('emailNormalized', $normalized)
            ->when($this->subject->id !== null, fn ($q) => $q->where('id', '!=', $this->subject->id))
            ->exists();

        if ($taken) {
            $fail(t('Another donor already uses this email address.', category: 'spare-change'));
        }
    }
}
