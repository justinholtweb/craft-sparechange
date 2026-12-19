<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\DateTimeHelper;
use DateTime;
use DateTimeZone;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/** Reports (Pro): headline numbers, breakdowns and the Gift Aid export. */
class ReportsController
{
    use BuildsScreens;

    /** The Gift Aid schedule's columns, in HMRC's order. */
    private const GIFT_AID_COLUMNS = ['Title', 'First name', 'Last name', 'House name or number', 'Postcode', 'Aggregated donations', 'Sponsored event', 'Donation date', 'Amount', 'Reference'];

    /**
     * Pro only. Checked per action, not in a constructor: the router keeps a controller instance,
     * so a constructor check would go stale in a long-running worker.
     */
    private function guard(): void
    {
        abort_unless(Plugin::getInstance()->allows('reports'), 404);
    }

    public function index(Request $request): CpScreenResponse
    {
        $this->guard();

        $plugin = Plugin::getInstance();
        [$from, $to] = $this->range($request);

        $campaigns = [];

        foreach ($plugin->reports->breakdown('campaignId', $from, $to) as $row) {
            $campaign = $row['key'] !== null ? Campaign::find()->id((int) $row['key'])->status(null)->one() : null;
            $campaigns[] = $row + ['label' => $campaign->title ?? t('No campaign', category: 'spare-change')];
        }

        $funds = [];

        foreach ($plugin->reports->breakdown('fundUid', $from, $to) as $row) {
            $funds[] = $row + ['label' => $row['key'] !== null
                ? ($plugin->funds->getFundByUid((string) $row['key'])->name ?? t('Deleted fund', category: 'spare-change'))
                : t('Unrestricted', category: 'spare-change')];
        }

        $gateways = [];

        foreach ($plugin->reports->breakdown('gateway', $from, $to) as $row) {
            $gateways[] = $row + ['label' => $plugin->gateways->getGatewayByHandle((string) $row['key'])?->getName() ?? ucfirst((string) $row['key'])];
        }

        return $this->screen(t('Reports', category: 'spare-change'), 'reports')
            ->contentTemplate('spare-change/reports/_content', [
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
                'reportsUrl' => cp_url('spare-change/reports'),
                'giftAidUrl' => cp_url('spare-change/reports/gift-aid'),
            ]);
    }

    /** The Gift Aid schedule as CSV, for HMRC's claim spreadsheet. */
    public function giftAid(Request $request): Response
    {
        $this->guard();

        [$from, $to] = $this->range($request);
        $rows = Plugin::getInstance()->reports->giftAidRows($from, $to);

        $out = fopen('php://temp', 'r+');
        fputcsv($out, self::GIFT_AID_COLUMNS, escape: '');

        foreach ($rows as $row) {
            // A cell starting with a formula character would run in Excel: prefix it.
            fputcsv($out, array_map(static fn (string $v) => preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $row), escape: '');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="gift-aid-'.$from->format('Y-m-d').'.csv"',
        ]);
    }

    /**
     * The period from the query (`from`/`to` dates in the system time zone), defaulting to the
     * last twelve months. `$to` is exclusive.
     *
     * @return array{0:DateTime,1:DateTime}
     */
    private function range(Request $request): array
    {
        $zone = new DateTimeZone(date_default_timezone_get());
        $from = DateTimeHelper::toDateTime($request->query('from')) ?: new DateTime('first day of this month', $zone)->modify('-11 months');
        $to = DateTimeHelper::toDateTime($request->query('to')) ?: new DateTime('today', $zone);

        $from = new DateTime($from->format('Y-m-d'), $zone)->setTime(0, 0);
        $to = new DateTime($to->format('Y-m-d'), $zone)->setTime(0, 0)->modify('+1 day');

        if ($to <= $from) {
            $to = (clone $from)->modify('+1 day');
        }

        return [$from->setTimezone(new DateTimeZone('UTC')), $to->setTimezone(new DateTimeZone('UTC'))];
    }
}
