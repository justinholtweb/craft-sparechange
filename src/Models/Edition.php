<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

/**
 * What each edition allows, in one place.
 *
 * Pure and static, taking `$isPro` rather than reaching for the plugin, so the boundary can be
 * tested without an application and read as the answer to "what exactly does Pro buy".
 *
 * The rule: **Lite is a complete donation desk for one-off gifts.** Everything that makes a single
 * gift *correct* — verified payments, the ledger, receipt numbers, offline and manual gifts,
 * refunds, donor records, campaigns with goals, Commerce mode — is Lite, because a plugin that
 * takes money has to be right in its cheapest edition. Pro is a fundraising *programme*:
 * sustained giving, donor self-service, the year-end tax cycle and reporting.
 *
 * Every check is a server-side gate. A downgraded site keeps its data and keeps *recording* —
 * renewals of subscriptions created under Pro still land in the ledger, because a downgrade must
 * never make money that really arrived disappear.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Edition
{
    /** Weekly / monthly / quarterly / yearly gifts through gateway subscriptions. */
    public static function allowsRecurring(bool $isPro): bool
    {
        return $isPro;
    }

    /** "Cover the processing fees" on the form. */
    public static function allowsFeeRecovery(bool $isPro): bool
    {
        return $isPro;
    }

    /** In honour / in memory dedications and e-cards. */
    public static function allowsTributes(bool $isPro): bool
    {
        return $isPro;
    }

    /** Funds and designations. */
    public static function allowsFunds(bool $isPro): bool
    {
        return $isPro;
    }

    /** Annual tax statements. */
    public static function allowsStatements(bool $isPro): bool
    {
        return $isPro;
    }

    /** The front-end donor portal. */
    public static function allowsPortal(bool $isPro): bool
    {
        return $isPro;
    }

    /** Peer-to-peer fundraiser pages. */
    public static function allowsFundraisers(bool $isPro): bool
    {
        return $isPro;
    }

    /** The reports screen and its exports. */
    public static function allowsReports(bool $isPro): bool
    {
        return $isPro;
    }

    /** UK Gift Aid declarations and the HMRC export. */
    public static function allowsGiftAid(bool $isPro): bool
    {
        return $isPro;
    }

    /** Donor-chosen currencies other than the base currency. */
    public static function allowsMultiCurrency(bool $isPro): bool
    {
        return $isPro;
    }

    /**
     * Every feature with its edition, for the settings screen's comparison table.
     *
     * @return array<string,bool> feature => available
     */
    public static function features(bool $isPro): array
    {
        return [
            'recurring' => self::allowsRecurring($isPro),
            'feeRecovery' => self::allowsFeeRecovery($isPro),
            'tributes' => self::allowsTributes($isPro),
            'funds' => self::allowsFunds($isPro),
            'statements' => self::allowsStatements($isPro),
            'portal' => self::allowsPortal($isPro),
            'fundraisers' => self::allowsFundraisers($isPro),
            'reports' => self::allowsReports($isPro),
            'giftAid' => self::allowsGiftAid($isPro),
            'multiCurrency' => self::allowsMultiCurrency($isPro),
        ];
    }
}
