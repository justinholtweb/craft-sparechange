<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Who is looking at the donor portal (Pro).
 *
 * Two ways in: a signed-in Craft user whose donor record is linked to them (or whose account email
 * matches one, which links it), or a single-use emailed link for donors with no account. The link's
 * token is stored only as a SHA-256 hash, expires, and is spent on first use; asking for one never
 * reveals whether an address is a donor.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Portal extends Component
{
    // Constants
    // =========================================================================

    public const SESSION_KEY = 'spare-change.portalDonor';
    public const LINK_PARAM = 'sc-key';

    // Public Methods
    // =========================================================================

    /** The donor the current visitor may see, or null. */
    public function getCurrentDonor(): ?Donor
    {
        $user = Craft::$app->getUser()->getIdentity();

        if ($user !== null) {
            $donor = Donor::find()->userId($user->id)->one();

            if ($donor === null && $user->email) {
                $donor = Donor::find()->email($user->email)->hasUser(false)->anonymized(false)->one();

                if ($donor !== null) {
                    Plugin::getInstance()->donors->linkUserIfVerified($donor, $user->id);
                }
            }

            if ($donor !== null) {
                return $donor;
            }
        }

        $id = Craft::$app->getSession()->get(self::SESSION_KEY);

        return is_int($id) ? Donor::find()->id($id)->anonymized(false)->one() : null;
    }

    /**
     * Emails a sign-in link if the address belongs to a donor. Silent either way.
     */
    public function requestLink(string $email): void
    {
        $donor = Donor::find()->email($email)->anonymized(false)->one();

        if ($donor === null) {
            return;
        }

        $cache = Craft::$app->getCache();
        $key = 'spare-change:portal-link:' . $donor->id;

        // One link per donor per minute, so the form can't be used to flood somebody's inbox.
        if ($cache->get($key)) {
            return;
        }

        $cache->set($key, 1, 60);
        $token = $this->createToken($donor);
        $link = UrlHelper::siteUrl(trim(Plugin::getInstance()->getSettings()->portalPath, '/'), [self::LINK_PARAM => $token]);

        Plugin::getInstance()->notifications->portalLink($donor, $link);
    }

    /** Creates a single-use token for a donor and returns it (the only time it exists in clear). */
    public function createToken(Donor $donor): string
    {
        $token = StringHelper::randomString(40);
        $minutes = max(1, Plugin::getInstance()->getSettings()->portalLinkMinutes);

        Db::insert(Table::PORTAL_TOKENS, [
            'donorId' => $donor->id,
            'tokenHash' => hash('sha256', $token),
            'expiresAt' => Db::prepareDateForDb((new DateTime())->modify("+$minutes minutes")),
        ]);

        return $token;
    }

    /**
     * Spends a token and signs the visitor in as its donor.
     */
    public function redeem(string $token): ?Donor
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        $hash = hash('sha256', $token);
        $row = (new Query())->from(Table::PORTAL_TOKENS)->where(['tokenHash' => $hash, 'usedAt' => null])->one();

        if ($row === null || \craft\helpers\DateTimeHelper::toDateTime($row['expiresAt']) < new DateTime()) {
            return null;
        }

        // Spend it with a conditional update: of two simultaneous clicks, one wins.
        $spent = Db::update(Table::PORTAL_TOKENS, ['usedAt' => Db::prepareDateForDb(new DateTime())], ['id' => $row['id'], 'usedAt' => null]);

        if ($spent !== 1) {
            return null;
        }

        $donor = Donor::find()->id((int)$row['donorId'])->anonymized(false)->one();

        if ($donor !== null && !Craft::$app->getRequest()->getIsConsoleRequest()) {
            Craft::$app->getSession()->set(self::SESSION_KEY, (int)$donor->id);
        }

        return $donor;
    }

    public function signOut(): void
    {
        Craft::$app->getSession()->remove(self::SESSION_KEY);
    }

    /** Removes spent and expired tokens. */
    public function prune(): int
    {
        return Db::delete(Table::PORTAL_TOKENS, [
            'or',
            ['not', ['usedAt' => null]],
            ['<', 'expiresAt', Db::prepareDateForDb(new DateTime())],
        ]);
    }
}
