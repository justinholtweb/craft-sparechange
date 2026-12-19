<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use craft\base\Component;
use craft\helpers\ArrayHelper;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use JustinHoltWeb\SpareChange\Models\DonationForm;

use function CraftCms\Cms\t;

/**
 * Donation forms, kept in project config (`spare-change.forms.{uid}`).
 *
 * Forms are deployment, not content: they are referenced by handle in templates and must be the
 * same on staging and production. Donations remember the form's *uid*, so deleting a form never
 * touches history.
 *
 * Read straight from project config with no mirror table — nothing holds a foreign key to a form.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Forms extends Component
{
    // Constants
    // =========================================================================

    public const CONFIG_KEY = 'spare-change.forms';

    // Properties
    // =========================================================================

    /** @var DonationForm[]|null */
    private ?array $_forms = null;

    /** @var DonationForm[] Registered in code with {@see register()}, keyed by handle. */
    private array $_runtime = [];

    // Public Methods
    // =========================================================================

    /**
     * @return DonationForm[] Sorted by name.
     */
    public function getAllForms(): array
    {
        if ($this->_forms !== null) {
            return $this->_forms;
        }

        $config = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY) ?? [];
        $forms = [];

        foreach ((array)$config as $uid => $data) {
            if (!is_array($data)) {
                continue;
            }

            $data = ProjectConfigHelper::unpackAssociativeArray($data);
            $form = new DonationForm();
            $form->setAttributes($data, false);
            $form->uid = (string)$uid;
            $forms[] = $form;
        }

        foreach ($this->_runtime as $form) {
            $forms[] = $form;
        }

        usort($forms, static fn(DonationForm $a, DonationForm $b) => strcasecmp($a->name, $b->name));

        return $this->_forms = $forms;
    }

    public function getFormByUid(string $uid): ?DonationForm
    {
        return ArrayHelper::firstWhere($this->getAllForms(), 'uid', $uid);
    }

    public function getFormByHandle(string $handle): ?DonationForm
    {
        return ArrayHelper::firstWhere($this->getAllForms(), 'handle', $handle);
    }

    public function saveForm(DonationForm $form, bool $runValidation = true): bool
    {
        if ($runValidation && !$form->validate()) {
            return false;
        }

        $existing = $this->getFormByHandle($form->handle);

        if ($existing !== null && $existing->uid !== $form->uid) {
            $form->addError('handle', t('That handle is already in use.', category: 'spare-change'));

            return false;
        }

        $form->uid ??= StringHelper::UUID();
        Craft::$app->getProjectConfig()->set(self::CONFIG_KEY . '.' . $form->uid, $form->getConfig(), "Save donation form “{$form->handle}”");
        $this->_forms = null;

        return true;
    }

    public function deleteForm(DonationForm $form): bool
    {
        if ($form->uid === null) {
            return false;
        }

        Craft::$app->getProjectConfig()->remove(self::CONFIG_KEY . '.' . $form->uid, "Delete donation form “{$form->handle}”");
        $this->_forms = null;

        return true;
    }

    /** The starter form a fresh install gets. */
    public function createDefault(string $currency): void
    {
        if ($this->getAllForms() !== []) {
            return;
        }

        $form = new DonationForm([
            'name' => t('Donate', category: 'spare-change'),
            'handle' => 'donate',
            'currency' => $currency,
            'levels' => [['amount' => 2500, 'label' => ''], ['amount' => 5000, 'label' => ''], ['amount' => 10000, 'label' => ''], ['amount' => 25000, 'label' => '']],
            'defaultAmount' => 5000,
        ]);

        $this->saveForm($form, false);
    }

    /**
     * Defines a form in code rather than project config — for a module that ships its own, or a
     * test suite that must not take the project-config lock. Lives for the request only.
     */
    public function register(DonationForm $form): void
    {
        $form->uid ??= StringHelper::UUID();
        $this->_runtime[$form->handle] = $form;
        $this->_forms = null;
    }

    public function reset(): void
    {
        $this->_forms = null;
    }
}
