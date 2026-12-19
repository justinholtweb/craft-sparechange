<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use DateTime;
use DateTimeZone;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Reports (Pro): a period's numbers, breakdowns by campaign, fund, gateway and frequency, a
 * monthly series, and the Gift Aid claim export.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class ReportsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!Plugin::getInstance()->allows('reports')) {
            throw new NotFoundHttpException();
        }

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_REPORTS);
        $plugin = Plugin::getInstance();
        [$from, $to] = $this->range();
        $campaigns = [];

        foreach ($plugin->reports->breakdown('campaignId', $from, $to) as $row) {
            $campaign = $row['key'] !== null ? Campaign::find()->id((int)$row['key'])->status(null)->one() : null;
            $campaigns[] = $row + ['label' => $campaign->title ?? t('No campaign', category: 'spare-change')];
        }

        $funds = [];

        foreach ($plugin->reports->breakdown('fundUid', $from, $to) as $row) {
            $funds[] = $row + ['label' => $row['key'] !== null ? ($plugin->funds->getFundByUid((string)$row['key'])->name ?? t('Deleted fund', category: 'spare-change')) : t('Unrestricted', category: 'spare-change')];
        }

        $gateways = [];

        foreach ($plugin->reports->breakdown('gateway', $from, $to) as $row) {
            $gateways[] = $row + ['label' => $plugin->gateways->getGatewayByHandle((string)$row['key'])?->getName() ?? ucfirst((string)$row['key'])];
        }

        return $this->renderTemplate('spare-change/reports/_index', [
            'from' => $from,
            'to' => (clone $to)->modify('-1 day'),
            'summary' => $plugin->reports->summary($from, $to),
            'monthly' => $plugin->reports->monthly($from, $to),
            'campaigns' => $campaigns,
            'funds' => $funds,
            'gateways' => $gateways,
            'frequencies' => $plugin->reports->breakdown('frequency', $from, $to),
            'currency' => $plugin->getSettings()->getBaseCurrency(),
            'giftAid' => $plugin->getSettings()->giftAidEnabled,
        ]);
    }

    /** The Gift Aid schedule as CSV, for HMRC's claim spreadsheet. */
    public function actionGiftAid(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_REPORTS);
        [$from, $to] = $this->range();
        $rows = Plugin::getInstance()->reports->giftAidRows($from, $to);

        $out = fopen('php://temp', 'r+');
        fputcsv($out, $rows !== [] ? array_keys($rows[0]) : ['Title', 'First name', 'Last name', 'House name or number', 'Postcode', 'Aggregated donations', 'Sponsored event', 'Donation date', 'Amount', 'Reference']);

        foreach ($rows as $row) {
            // A leading = + - @ would be a formula in a spreadsheet; names come from strangers.
            fputcsv($out, array_map(static fn(string $v) => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $row));
        }

        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);

        return $this->response->sendContentAsFile($csv, 'gift-aid-' . $from->format('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    /**
     * The period from the query (`from`/`to` dates in the system time zone), defaulting to the
     * last twelve months. `$to` is exclusive.
     *
     * @return array{0:DateTime,1:DateTime}
     */
    private function range(): array
    {
        $zone = new DateTimeZone(date_default_timezone_get());
        $from = DateTimeHelper::toDateTime($this->request->getQueryParam('from')) ?: (new DateTime('first day of this month', $zone))->modify('-11 months');
        $to = DateTimeHelper::toDateTime($this->request->getQueryParam('to')) ?: new DateTime('today', $zone);

        $from = (new DateTime($from->format('Y-m-d'), $zone))->setTime(0, 0);
        $to = (new DateTime($to->format('Y-m-d'), $zone))->setTime(0, 0)->modify('+1 day');

        if ($to <= $from) {
            $to = (clone $from)->modify('+1 day');
        }

        return [$from->setTimezone(new DateTimeZone('UTC')), $to->setTimezone(new DateTimeZone('UTC'))];
    }
}
