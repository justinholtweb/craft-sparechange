<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\validators;

use justinholtweb\sparechange\Plugin;
use yii\validators\Validator;

/**
 * Validates Spare Change's options on a Commerce donation line item, so a forged campaign, fund or
 * out-of-range amount is a cart error rather than a ledger row.
 *
 * A class rather than an inline closure: Commerce is optional, and this file is only autoloaded
 * once Commerce has asked for a line item's rules.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonationLineItemValidator extends Validator
{
    public function validateAttribute($model, $attribute): void
    {
        if (!$model instanceof \craft\commerce\models\LineItem) {
            return;
        }

        foreach (Plugin::getInstance()->commerceBridge->validateLineItem($model) as $error) {
            $this->addError($model, $attribute, $error);
        }
    }
}
