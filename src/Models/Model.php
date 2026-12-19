<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

use CraftCms\Cms\Component\Component;
use JustinHoltWeb\SpareChange\Models\Concerns\NormalizesInput;
use Override;

/**
 * Base for Spare Change's configuration models (forms, funds, subscriptions).
 *
 * Craft 6 validates components with Laravel rules (`getRules()`). Cross-field checks ("add an
 * amount or allow a custom one", "the maximum must be at least the minimum") go in `checks()`,
 * which runs after the rules on a full `validate()`.
 */
abstract class Model extends Component
{
    use NormalizesInput;

    /** @param array<string, mixed>|object $config */
    public function __construct(array|object $config = [])
    {
        parent::__construct(static::normalizeInput(is_object($config) ? (array) $config : $config));
    }

    /** @param array<string, mixed> $values */
    #[Override]
    public function setAttributes($values): void
    {
        parent::setAttributes(static::normalizeInput($values));
    }

    #[Override]
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        parent::validate($attributeNames, $clearErrors);

        if ($attributeNames === null) {
            $this->checks();
        }

        return $this->errors()->isEmpty();
    }

    public function addError(string $attribute, string $message): void
    {
        $this->errors()->add($attribute, $message);
    }

    public function hasErrors(?string $attribute = null): bool
    {
        return $attribute === null ? $this->errors()->isNotEmpty() : $this->errors()->has($attribute);
    }

    /**
     * Errors as plain arrays: every attribute's messages, or one attribute's.
     *
     * @return array<string, array<int, string>>|array<int, string>
     */
    public function getErrors(?string $attribute = null): array
    {
        return $attribute === null ? $this->errors()->getMessages() : $this->errors()->get($attribute);
    }

    /** Cross-field validation, run after the rules. Report problems with `addError()`. */
    protected function checks(): void {}
}
