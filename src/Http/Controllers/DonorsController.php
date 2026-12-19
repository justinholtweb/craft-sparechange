<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/** A donor's screen, their details and erasure. The list is Craft's own element index. */
class DonorsController
{
    use BuildsScreens;
    use RespondsWithFlash;

    public function show(int $donorId): CpScreenResponse
    {
        $donor = $this->donor($donorId);
        $plugin = Plugin::getInstance();
        $variables = [
            'donor' => $donor,
            'donations' => Donation::find()->donorId($donor->id)->orderBy('elements.dateCreated', 'desc')->limit(200)->all(),
            'subscriptions' => $plugin->subscriptions->getByDonor((int) $donor->id),
            'years' => $plugin->allows('statements') ? $plugin->statements->yearsFor($donor) : [],
            'canManage' => $this->can(Plugin::PERMISSION_MANAGE_DONORS) && ! $donor->getIsAnonymized(),
            'canAnonymize' => $this->can(Plugin::PERMISSION_ANONYMIZE_DONORS) && ! $donor->getIsAnonymized(),
            'saveUrl' => cp_url("spare-change/donors/{$donor->id}"),
        ];

        return $this->screen($donor->getName(), 'donors', [t('Donors', category: 'spare-change') => 'spare-change/donors'])
            ->additionalButtonsTemplate('spare-change/donors/_buttons', $variables)
            ->contentTemplate('spare-change/donors/_view', $variables)
            ->metaSidebarTemplate('spare-change/donors/_meta', $variables);
    }

    /** Staff edit of the contact details. The Donor element allowlists what a request may set. */
    public function save(Request $request, int $donorId): Response
    {
        $donor = $this->donor($donorId);

        if ($donor->getIsAnonymized()) {
            return $this->asFailure(t('An anonymized donor can’t be edited.', category: 'spare-change'));
        }

        $values = [];

        foreach (['email', 'firstName', 'lastName', 'phone'] as $attribute) {
            if ($request->has($attribute)) {
                $value = trim((string) $request->input($attribute));
                $values[$attribute] = $value !== '' ? $value : null;
            }
        }

        if (is_array($address = $request->input('address'))) {
            $values['address'] = $address;
        }

        $donor->setAttributesFromRequest($values);

        if (! Elements::saveElement($donor)) {
            return $this->asFailure(t('Couldn’t save the donor.', category: 'spare-change'), [
                'errors' => $donor->errors()->getMessages(),
            ]);
        }

        return $this->asSuccess(t('Donor saved.', category: 'spare-change'));
    }

    public function anonymize(int $donorId): Response
    {
        Plugin::getInstance()->donors->anonymize($this->donor($donorId));

        return $this->asSuccess(t('Donor anonymized. Their gifts stay in the ledger without their personal details.', category: 'spare-change'));
    }

    private function donor(int $id): Donor
    {
        return Donor::find()->id($id)->one() ?? abort(404);
    }
}
