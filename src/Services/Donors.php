<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Search;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Database\Sql;
use Throwable;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Database\Tables;

/**
 * Donor records: who gave, keyed by normalised email, and their personal data's lifecycle.
 *
 * **Created on payment, not on intent.** A donor is attached when a donation is *paid*, so
 * abandoned checkouts and card-testing bots never leave donor records behind.
 *
 * **A gift can't edit a donor.** A guest donating under an existing donor's email adds a donation
 * to that donor and fills in blanks, but never overwrites a stored name or address — otherwise
 * anybody could edit a donor record by giving a dollar. The donation keeps its own snapshot.
 *
 * **User deletion.** Soft-deleting a Craft user marks their donor for erasure but keeps the link
 * (the user can be restored, which clears the mark). Hard deletion — directly, or by garbage
 * collection purging the trash, which fires no element events and just nulls the foreign key —
 * leads to anonymisation: by the delete handler in the first case, by
 * {@see collectGarbage()} in the second.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Donors
{
    // Public Methods
    // =========================================================================

    public function getDonorById(int $id): ?Donor
    {
        return Donor::find()->id($id)->one();
    }

    public function getDonorByEmail(string $email): ?Donor
    {
        return Donor::find()->email($email)->one();
    }

    public function getDonorByUser(User $user): ?Donor
    {
        return Donor::find()->userId($user->id)->one();
    }

    /**
     * The donor for a paid donation: found by email or created, with blanks filled from the
     * donation's snapshot and the giving user linked when their account email matches.
     */
    public function attach(Donation $donation): ?Donor
    {
        if ($donation->donorId !== null) {
            return $this->getDonorById($donation->donorId);
        }

        $email = Donor::normalizeEmail($donation->email);

        if ($email === null) {
            return null;
        }

        $donor = $this->getDonorByEmail($email);

        if ($donor === null) {
            $donor = new Donor([
                'email' => $donation->email,
                'firstName' => $donation->firstName,
                'lastName' => $donation->lastName,
                'phone' => $donation->phone,
            ]);
            $donor->setAddress($donation->getAddress());

            try {
                if (!Elements::saveElement($donor)) {
                    $donor = null;
                }
            } catch (UniqueConstraintViolationException) {
                // Created by a concurrent payment from the same person.
                $donor = null;
            }

            $donor ??= $this->getDonorByEmail($email);

            if ($donor === null) {
                Log::warning("Could not create a donor for donation {$donation->reference}.");

                return null;
            }
        } elseif ($donor->anonymizedAt === null) {
            $changed = false;

            foreach (['firstName', 'lastName', 'phone'] as $attribute) {
                if (($donor->$attribute === null || $donor->$attribute === '') && $donation->$attribute) {
                    $donor->$attribute = $donation->$attribute;
                    $changed = true;
                }
            }

            if ($donor->getAddress() === [] && $donation->getAddress() !== []) {
                $donor->setAddress($donation->getAddress());
                $changed = true;
            }

            if ($changed) {
                Elements::saveElement($donor, false);
            }
        }

        $this->linkUserIfVerified($donor, $donation->userId);

        Sql::update(Tables::DONATIONS, ['donorId' => $donor->id], ['id' => $donation->id], false);
        $donation->donorId = $donor->id;

        if ($donation->giftAid && $donor->giftAidDeclaredAt === null) {
            Sql::update(Tables::DONORS, ['giftAidDeclaredAt' => Sql::date(new DateTime())], ['id' => $donor->id], false);
        }

        return $donor;
    }

    /**
     * Links a donor to the user who gave, but only when that user's own email is the donor's: an
     * account is the only proof a giver owns the address they typed.
     */
    public function linkUserIfVerified(Donor $donor, ?int $userId): void
    {
        if ($userId === null || $donor->userId !== null || $donor->anonymizedAt !== null) {
            return;
        }

        $user = Users::getUserById($userId);

        if ($user === null || Donor::normalizeEmail($user->email) !== $donor->emailNormalized) {
            return;
        }

        Sql::update(Tables::DONORS, ['userId' => $user->id], ['id' => $donor->id, 'userId' => null], false);
        $donor->userId = $user->id;
    }

    /**
     * Recomputes lifetime giving from the ledger. Idempotent: never an increment.
     */
    public function recomputeTotals(int $donorId): void
    {
        $paidAt = Sql::column('paidAt');
        $row = DB::table(Tables::DONATIONS)
            ->selectRaw($this->netBaseExpression().' as net, COUNT(*) as n, MIN('.$paidAt.') as first, MAX('.$paidAt.') as last')
            ->where('donorId', $donorId)
            ->where('testMode', false)
            ->whereIn('paymentStatus', DonationStatus::countingValues())
            ->first();

        Sql::update(Tables::DONORS, [
            'lifetimeAmount' => (int) ($row->net ?? 0),
            'donationCount' => (int) ($row->n ?? 0),
            'firstDonationAt' => $row->first ?? null,
            'lastDonationAt' => $row->last ?? null,
        ], ['id' => $donorId], false);
    }

    /**
     * SQL for "each counting donation's gift in the base currency, net of any partial refund".
     */
    public function netBaseExpression(): string
    {
        [$refunded, $total, $base] = [Sql::column('refundedAmount'), Sql::column('totalAmount'), Sql::column('baseAmount')];

        return "COALESCE(SUM(CASE WHEN $refunded > 0 AND $total > 0 "
            ."THEN ROUND($base * 1.0 * ($total - $refunded) / $total) "
            ."ELSE $base END), 0)";
    }

    // Privacy
    // -------------------------------------------------------------------------

    /**
     * Removes a donor's personal data and keeps the financial record.
     *
     * Kept: amounts, dates, campaign, fund, gateway references, receipt numbers — a charity is
     * generally obliged to retain those. Removed: name, email, phone, address, comments and
     * tribute recipients on the donor and on every donation's snapshot, the hashed IP, any
     * outstanding portal links, and the search index entries that held them.
     */
    public function anonymize(Donor $donor): void
    {
        if ($donor->anonymizedAt !== null) {
            return;
        }

        $now = Sql::date(new DateTime());
        DB::beginTransaction();

        try {
            Sql::update(Tables::DONORS, [
                'userId' => null,
                'email' => null,
                'emailNormalized' => null,
                'firstName' => null,
                'lastName' => null,
                'phone' => null,
                'address' => null,
                'gatewayRefs' => null,
                'erasureRequestedAt' => null,
                'anonymizedAt' => $now,
            ], ['id' => $donor->id], false);

            Sql::update(Tables::DONATIONS, [
                'firstName' => null,
                'lastName' => null,
                'email' => null,
                'phone' => null,
                'address' => null,
                'comment' => null,
                'tributeRecipientName' => null,
                'tributeRecipientEmail' => null,
                'tributeMessage' => null,
                'ipHash' => null,
                'userId' => null,
                'anonymizedAt' => $now,
            ], ['donorId' => $donor->id], false);

            Sql::delete(Tables::PORTAL_TOKENS, ['donorId' => $donor->id]);

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        // The search index holds the old keywords; rebuild them from the scrubbed rows.
        if (($fresh = Donor::find()->id($donor->id)->one()) !== null) {
            Search::indexElementAttributes($fresh);
        }

        foreach (Donation::find()->donorId($donor->id)->all() as $donation) {
            Search::indexElementAttributes($donation);
        }

        Log::info("Spare Change anonymized donor {$donor->id}.");
    }

    /**
     * Before a user is deleted (read now: a hard delete nulls the foreign key before anything
     * that runs after the delete could see it).
     */
    public function handleUserBeforeDelete(User $user, bool $hardDelete): void
    {
        if ($user->id === null) {
            return;
        }

        $settings = Plugin::getInstance()->getSettings();

        $hard = $hardDelete || $user->hardDelete;

        foreach (Donor::find()->userId($user->id)->all() as $donor) {
            if ($settings->onUserDelete === Settings::ON_USER_DELETE_DETACH) {
                if ($hard) {
                    Sql::update(Tables::DONORS, ['userId' => null], ['id' => $donor->id], false);
                }

                continue;
            }

            if ($hard) {
                $this->anonymize($donor);
            } else {
                Sql::update(Tables::DONORS, ['erasureRequestedAt' => Sql::date(new DateTime())], ['id' => $donor->id], false);
            }
        }
    }

    /** A restored user takes their donor record back intact. */
    public function handleUserRestored(User $user): void
    {
        if ($user->id !== null) {
            Sql::update(Tables::DONORS, ['erasureRequestedAt' => null], ['userId' => $user->id], false);
        }
    }

    /**
     * Anonymises donors whose user was purged from the trash.
     *
     * Craft's GC deletes trashed users with SQL, so the only trace is a donor still marked for
     * erasure whose `userId` the foreign key has nulled.
     *
     * @return int how many were anonymised
     */
    public function collectGarbage(): int
    {
        if (Plugin::getInstance()->getSettings()->onUserDelete !== Settings::ON_USER_DELETE_ANONYMIZE) {
            return 0;
        }

        $count = 0;

        foreach (Donor::find()->erasureRequested()->hasUser(false)->anonymized(false)->all() as $donor) {
            $this->anonymize($donor);
            $count++;
        }

        return $count;
    }
}
