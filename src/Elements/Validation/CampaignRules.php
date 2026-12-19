<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Validation;

use Closure;
use CraftCms\Cms\Element\Validation\ElementRules;
use Illuminate\Validation\Rule;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Enums\GoalType;
use JustinHoltWeb\SpareChange\Plugin;
use Override;

use function CraftCms\Cms\t;

/**
 * @extends ElementRules<Campaign>
 *
 * @property Campaign $subject
 */
class CampaignRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'goalType' => [Rule::in(array_map(static fn (GoalType $type) => $type->value, GoalType::cases()))],
            'goalCount' => ['integer', 'min:0'],
            'story' => ['nullable', 'string', 'max:20000'],
            'formUid' => ['nullable', $this->formExists(...)],
            'goalAmount' => [$this->goalAmountReadable(...)],
            'endDate' => ['nullable', $this->endsAfterStart(...)],
        ];
    }

    private function formExists(?string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && $value !== '' && Plugin::getInstance()->forms->getFormByUid($value) === null) {
            $fail(t('Choose a donation form that exists.', category: 'spare-change'));
        }
    }

    private function goalAmountReadable(?string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->subject->goalAmountInvalid) {
            $fail(t('Enter the goal as an amount, like 5000 or 5000.00.', category: 'spare-change'));
        }
    }

    private function endsAfterStart(?string $attribute, mixed $value, Closure $fail): void
    {
        $subject = $this->subject;

        if ($subject->startDate !== null && $subject->endDate !== null && $subject->endDate <= $subject->startDate) {
            $fail(t('The campaign must end after it starts.', category: 'spare-change'));
        }
    }
}
