<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\Tab;
use CraftCms\Cms\Ui\Ui;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\t;

/**
 * Spare Change's settings screen (Settings → Plugins → Spare Change).
 *
 * In 5.x these were five screens of Spare Change's own; Craft 6 has a standard plugin settings
 * screen, so they are tabs on it. Forms, funds, the campaign field layout and the webhook log stay
 * on Spare Change's own screens, because they aren't plugin settings.
 *
 * Credentials are meant to be environment variable references (`$STRIPE_SECRET_KEY`), so the
 * project config never holds a live key.
 */
final class SettingsUi
{
    public static function make(Plugin $plugin): Ui
    {
        return Ui::make([
            Tab::make('sc-general', self::t('General'), self::general($plugin)),
            Tab::make('sc-gateways', self::t('Gateways'), self::gateways()),
            Tab::make('sc-receipts', self::t('Receipts and email'), self::receipts()),
            Tab::make('sc-privacy', self::t('Privacy and abuse'), self::privacy()),
        ]);
    }

    /** @return array<int, mixed> */
    private static function general(Plugin $plugin): array
    {
        $pro = $plugin->isPro();

        $nodes = [
            Field::make(self::t('Test mode'), Lightswitch::make('testMode'))
                ->instructions(self::t('Uses the test keys, marks donations as tests and keeps them out of every total. Set it with an environment variable in `config/craft/spare-change.php` so production stays live.')),
            Field::make(self::t('Base currency'), Text::make('baseCurrency')->maxLength(3)->size(5))
                ->instructions(self::t('Goals, totals and reports are kept in this currency.')),

            Heading::make('sc-pages', self::t('Pages')),
            Field::make(self::t('Campaign URI format'), Text::make('campaignUriFormat')->monospace()),
            Field::make(self::t('Campaign template'), Text::make('campaignTemplate')->monospace())
                ->instructions(Templates::isOverridden('campaign')
                    ? self::t('Leave blank for the built-in page. This site already overrides it.')
                    : self::t('Leave blank for the built-in page. To change it, copy it to `templates/_spare-change/campaign.twig`.')),
            Field::make(self::t('Thank-you page path'), Text::make('donationPath')->monospace()),
        ];

        if ($pro) {
            array_push($nodes,
                Field::make(self::t('Donor portal'), Lightswitch::make('portalEnabled')),
                Field::make(self::t('Donor portal path'), Text::make('portalPath')->monospace()),
                Field::make(self::t('Portal sign-in links last (minutes)'), Number::make('portalLinkMinutes')->min(1)),
                Field::make(self::t('Peer-to-peer fundraiser pages'), Lightswitch::make('fundraisersEnabled')),
                Field::make(self::t('Fundraiser page URI format'), Text::make('fundraiserUriFormat')->monospace()),
                Field::make(self::t('Start-a-fundraiser path'), Text::make('fundraiserStartPath')->monospace()),

                Heading::make('sc-currencies', self::t('Other currencies')),
                Field::make(self::t('Exchange rates'), Table::make('exchangeRates')->columns([
                    'currency' => ['heading' => self::t('Currency'), 'type' => 'singleline', 'code' => true],
                    'rate' => ['heading' => self::t('Rate'), 'type' => 'singleline'],
                ])->addRowLabel(self::t('Add a currency')))
                    ->instructions(self::t('How many units of the base currency one unit of each currency is worth. Donors can give in a form’s extra currencies only when a rate is set here.')),

                Heading::make('sc-gift-aid', self::t('Gift Aid')),
                Field::make(self::t('Offer Gift Aid on GBP donations'), Lightswitch::make('giftAidEnabled')),
                Field::make(self::t('Declaration'), Textarea::make('giftAidDeclaration')->rows(4)),
            );
        } elseif (Plugin::$offerPro) {
            $nodes[] = Callout::make('sc-edition', self::t('Recurring giving, fee recovery, tributes, funds, annual statements, the donor portal, fundraiser pages, reports, Gift Aid and other currencies come with Spare Change Pro.'));
        }

        return $nodes;
    }

    /** @return array<int, mixed> */
    private static function gateways(): array
    {
        $secret = static fn (string $label, string $attribute, string $env) => Field::make($label, Text::make($attribute)->monospace()->placeholder('$'.$env));

        return [
            Heading::make('sc-stripe', 'Stripe'),
            Field::make(self::t('Take card payments with Stripe'), Lightswitch::make('stripeEnabled')),
            Field::make(self::t('Payment page'), Choice::make('stripeMode')->options([
                ['label' => self::t('Stripe Checkout'), 'value' => Settings::STRIPE_CHECKOUT],
                ['label' => self::t('Payment Element (embedded)'), 'value' => Settings::STRIPE_ELEMENTS],
            ]))->instructions(self::t('Checkout sends the donor to a Stripe-hosted page and works without JavaScript. The Payment Element embeds the card form in yours.')),
            $secret(self::t('Publishable key'), 'stripePublishableKey', 'STRIPE_PUBLISHABLE_KEY'),
            $secret(self::t('Secret key'), 'stripeSecretKey', 'STRIPE_SECRET_KEY'),
            $secret(self::t('Webhook signing secret'), 'stripeWebhookSecret', 'STRIPE_WEBHOOK_SECRET'),
            $secret(self::t('Test publishable key'), 'stripeTestPublishableKey', 'STRIPE_TEST_PUBLISHABLE_KEY'),
            $secret(self::t('Test secret key'), 'stripeTestSecretKey', 'STRIPE_TEST_SECRET_KEY'),
            $secret(self::t('Test webhook signing secret'), 'stripeTestWebhookSecret', 'STRIPE_TEST_WEBHOOK_SECRET'),
            Callout::make('sc-stripe-webhook', self::t('Webhook endpoint: `{url}`. Add it in Stripe (Developers → Webhooks) with these events: checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, payment_intent.succeeded, payment_intent.processing, payment_intent.payment_failed, charge.refunded, charge.dispute.created, charge.dispute.closed, invoice.paid, invoice.payment_failed, customer.subscription.created, customer.subscription.updated, customer.subscription.deleted.', ['url' => self::webhookUrl('stripe')])),
            Field::make(self::t('Fee recovery rate (basis points)'), Number::make('stripeFeePercent')->min(0)->max(5000))
                ->instructions(self::t('290 = 2.9%')),
            Field::make(self::t('Fee recovery fixed part (minor units)'), Number::make('stripeFeeFixed')->min(0)),

            Heading::make('sc-paypal', 'PayPal'),
            Field::make(self::t('Take payments with PayPal'), Lightswitch::make('paypalEnabled')),
            $secret(self::t('Client ID'), 'paypalClientId', 'PAYPAL_CLIENT_ID'),
            $secret(self::t('Secret'), 'paypalSecret', 'PAYPAL_SECRET'),
            $secret(self::t('Webhook ID'), 'paypalWebhookId', 'PAYPAL_WEBHOOK_ID'),
            $secret(self::t('Sandbox client ID'), 'paypalSandboxClientId', 'PAYPAL_SANDBOX_CLIENT_ID'),
            $secret(self::t('Sandbox secret'), 'paypalSandboxSecret', 'PAYPAL_SANDBOX_SECRET'),
            $secret(self::t('Sandbox webhook ID'), 'paypalSandboxWebhookId', 'PAYPAL_SANDBOX_WEBHOOK_ID'),
            Field::make(self::t('Webhook verification'), Choice::make('paypalWebhookVerification')->options([
                ['label' => self::t('Ask PayPal (verify-webhook-signature API)'), 'value' => Settings::PAYPAL_VERIFY_API],
                ['label' => self::t('Verify the certificate offline'), 'value' => Settings::PAYPAL_VERIFY_CERTIFICATE],
            ]))->instructions(self::t('Asking PayPal is the recommended way and needs no certificate handling. The offline check verifies PayPal’s certificate (fetched only from PayPal, no redirects, chained to a trusted CA) and works if PayPal’s API is slow.')),
            Field::make(self::t('Brand name on PayPal’s page'), Text::make('paypalBrandName')),
            Callout::make('sc-paypal-webhook', self::t('Webhook endpoint: `{url}`. Add it in your PayPal app with: PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.PENDING, PAYMENT.CAPTURE.DENIED, PAYMENT.CAPTURE.REFUNDED, PAYMENT.SALE.COMPLETED, PAYMENT.SALE.REFUNDED, BILLING.SUBSCRIPTION.ACTIVATED, BILLING.SUBSCRIPTION.CANCELLED, BILLING.SUBSCRIPTION.SUSPENDED, BILLING.SUBSCRIPTION.EXPIRED, BILLING.SUBSCRIPTION.PAYMENT.FAILED. Then paste its webhook ID above.', ['url' => self::webhookUrl('paypal')])),
            Field::make(self::t('Fee recovery rate (basis points)'), Number::make('paypalFeePercent')->min(0)->max(5000)),
            Field::make(self::t('Fee recovery fixed part (minor units)'), Number::make('paypalFeeFixed')->min(0)),

            Heading::make('sc-offline', self::t('Offline')),
            Field::make(self::t('Accept pledges paid by check or transfer'), Lightswitch::make('offlineEnabled'))
                ->instructions(self::t('They stay pending until someone marks them received.')),
            Field::make(self::t('Label on the form'), Text::make('offlineLabel')),
            Field::make(self::t('Instructions'), Textarea::make('offlineInstructions')->rows(3)),
        ];
    }

    /** @return array<int, mixed> */
    private static function receipts(): array
    {
        return [
            Heading::make('sc-organization', self::t('Your organization')),
            Field::make(self::t('Name'), Text::make('organizationName')),
            Field::make(self::t('Address'), Textarea::make('organizationAddress')->rows(3)),
            Field::make(self::t('Tax ID'), Text::make('organizationTaxId'))
                ->instructions(self::t('EIN, registered charity number or similar. Printed on receipts and statements.')),

            Heading::make('sc-receipt-numbers', self::t('Receipt numbers')),
            Field::make(self::t('Prefix'), Text::make('receiptPrefix')->monospace()->size(10)),
            Field::make(self::t('Digits'), Number::make('receiptPadding')->min(1)->max(12)),
            Field::make(self::t('Restart every year'), Lightswitch::make('receiptYearly')),
            Field::make(self::t('Receipt footer'), Textarea::make('receiptFooter')->rows(3))
                ->instructions(self::t('Your tax-deductibility statement.')),

            Heading::make('sc-email', self::t('Email')),
            Field::make(self::t('Email receipts to donors'), Lightswitch::make('sendReceipts')),
            Field::make(self::t('Send tribute cards'), Lightswitch::make('sendTributeCards')),
            Field::make(self::t('Tell these people about every donation'), Text::make('notifyEmails'))
                ->instructions(self::t('Comma-separated email addresses.')),
            Field::make(self::t('Send email from the queue'), Lightswitch::make('queueEmails'))
                ->instructions(self::t('Recommended: webhooks answer at once and the mail goes out a moment later.')),
        ];
    }

    /** @return array<int, mixed> */
    private static function privacy(): array
    {
        return [
            Heading::make('sc-abuse', self::t('Spam and abuse')),
            Field::make(self::t('Payments per IP per hour'), Number::make('rateLimit')->min(0))
                ->instructions(self::t('0 means no limit.')),
            Field::make(self::t('Card-testing threshold'), Number::make('cardTestingThreshold')->min(0))
                ->instructions(self::t('Failed payments from one IP in an hour before it’s blocked for the hour.')),
            Field::make(self::t('Minimum seconds on the form'), Number::make('minSubmitSeconds')->min(0)),

            Heading::make('sc-privacy-heading', self::t('Privacy')),
            Field::make(self::t('When a donor’s user account is deleted'), Choice::make('onUserDelete')->options([
                ['label' => self::t('Anonymize their donor record'), 'value' => Settings::ON_USER_DELETE_ANONYMIZE],
                ['label' => self::t('Just unlink it'), 'value' => Settings::ON_USER_DELETE_DETACH],
            ]))->instructions(self::t('Anonymizing keeps amounts, dates and receipt numbers and removes name, email, phone and address. Soft-deleted accounts are anonymized only once purged from the trash.')),
            Field::make(self::t('Close unpaid donations after (hours)'), Number::make('abandonAfterHours')->min(1)),
            Field::make(self::t('Keep webhook payloads for (days)'), Number::make('webhookRetentionDays')->min(1)),
        ];
    }

    private static function webhookUrl(string $gateway): string
    {
        return action_url('spare-change/webhooks/receive', ['gateway' => $gateway]);
    }

    /** @param array<string, mixed> $params */
    private static function t(string $message, array $params = []): string
    {
        return t($message, $params, category: 'spare-change');
    }
}
