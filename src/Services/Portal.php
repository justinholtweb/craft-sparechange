<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Str;
use DateTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Database\Tables;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\site_url;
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
class Portal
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
        $user = currentUserElement();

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

        $id = app()->runningInConsole() ? null : session()->get(self::SESSION_KEY);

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

        // One link per donor per minute, so the form can't be used to flood somebody's inbox.
        // `add` is atomic: of two requests at once, one sends.
        if (! Cache::add('spare-change:portal-link:'.$donor->id, 1, 60)) {
            return;
        }

        $token = $this->createToken($donor);
        $link = site_url(trim(Plugin::getInstance()->getSettings()->portalPath, '/'), [self::LINK_PARAM => $token]);

        Plugin::getInstance()->notifications->portalLink($donor, $link);
    }

    /** Creates a single-use token for a donor and returns it (the only time it exists in clear). */
    public function createToken(Donor $donor): string
    {
        $token = Str::random(40);
        $minutes = max(1, Plugin::getInstance()->getSettings()->portalLinkMinutes);

        Sql::insert(Tables::PORTAL_TOKENS, [
            'donorId' => $donor->id,
            'tokenHash' => hash('sha256', $token),
            'expiresAt' => Sql::date((new DateTime())->modify("+$minutes minutes")),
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
        $row = DB::table(Tables::PORTAL_TOKENS)->where('tokenHash', $hash)->whereNull('usedAt')->first();
        $expires = $row !== null ? DateTimeHelper::toDateTime($row->expiresAt) : false;

        if ($row === null || $expires === false || $expires < new DateTime()) {
            return null;
        }

        // Spend it with a conditional update: of two simultaneous clicks, one wins.
        $spent = Sql::update(Tables::PORTAL_TOKENS, ['usedAt' => Sql::date(new DateTime())], ['id' => (int) $row->id, 'usedAt' => null]);

        if ($spent !== 1) {
            return null;
        }

        $donor = Donor::find()->id((int) $row->donorId)->anonymized(false)->one();

        if ($donor !== null && ! app()->runningInConsole()) {
            // A new session id on sign-in, so a session id planted before the click is worthless.
            session()->regenerate();
            session()->put(self::SESSION_KEY, (int) $donor->id);
        }

        return $donor;
    }

    public function signOut(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /** Removes spent and expired tokens. */
    public function prune(): int
    {
        $now = Sql::now();

        return DB::table(Tables::PORTAL_TOKENS)
            ->where(static fn (Builder $q) => $q->whereNotNull('usedAt')->orWhere('expiresAt', '<', $now))
            ->delete();
    }
}
