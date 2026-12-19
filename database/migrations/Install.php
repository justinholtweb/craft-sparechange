<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Database\Migrations;

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;

/**
 * The whole schema, the same shape as Spare Change 5's. A site upgrading from 5.x already has
 * these tables, so each is only created when it's missing.
 *
 * Money is `bigint` minor units beside a `char(3)` currency on every row that holds an amount.
 * The idempotency keys the ledger depends on are unique indexes here, not checks in PHP:
 * `(gateway, eventId)` on webhooks, `(gateway, transactionRef)` on donations,
 * `(gateway, gatewaySubscriptionRef)` on subscriptions, `receiptNumber`, `reference`.
 */
class Install extends Migration
{
    public function up(): void
    {
        $this->createCampaigns();
        $this->createDonors();
        $this->createSubscriptionsAndDonations();
        $this->createWebhooks();
        $this->createDonationEvents();
        $this->createSupportTables();
    }

    public function down(): void
    {
        // Uninstalling doesn't remove a plugin's elements, so delete them (the element rows
        // cascade to the plugin tables). Search rows have no foreign key.
        $ids = DB::table(Table::ELEMENTS)
            ->whereIn('type', [Campaign::class, Donation::class, Donor::class])
            ->pluck('id')
            ->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ([Table::SEARCHINDEX, Table::SEARCHINDEXQUEUE] as $searchTable) {
                if (Schema::hasTable($searchTable)) {
                    DB::table($searchTable)->whereIn('elementId', $chunk)->delete();
                }
            }

            DB::table(Table::ELEMENTS)->whereIn('id', $chunk)->delete();
        }

        // Donations and subscriptions point at each other, so there is no order to drop them in.
        Schema::disableForeignKeyConstraints();

        foreach ([
            Tables::PORTAL_TOKENS,
            Tables::DONATION_EVENTS,
            Tables::DONATIONS,
            Tables::SUBSCRIPTIONS,
            Tables::WEBHOOKS,
            Tables::RECEIPT_COUNTERS,
            Tables::GATEWAY_CACHE,
            Tables::DONORS,
            Tables::CAMPAIGNS,
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::enableForeignKeyConstraints();
    }

    private function createCampaigns(): void
    {
        if (Schema::hasTable(Tables::CAMPAIGNS)) {
            return;
        }

        Schema::create(Tables::CAMPAIGNS, function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('parentId')->nullable();
            $table->integer('ownerId')->nullable();
            $table->char('formUid', 36)->nullable();
            $table->string('goalType', 16)->default('amount');
            $table->bigInteger('goalAmount')->default(0);
            $table->integer('goalCount')->default(0);
            $table->dateTime('startDate')->nullable();
            $table->dateTime('endDate')->nullable();
            $table->boolean('acceptDonations')->default(true);
            $table->boolean('allowFundraisers')->default(false);
            $table->boolean('approveFundraisers')->default(true);
            $table->text('story')->nullable();
            $table->bigInteger('raisedAmount')->default(0);
            $table->integer('donationCount')->default(0);
            $table->integer('donorCount')->default(0);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');

            $table->index(['parentId']);
            $table->index(['ownerId']);

            $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
            $table->foreign('parentId')->references('id')->on(Tables::CAMPAIGNS)->nullOnDelete();
            $table->foreign('ownerId')->references('id')->on(Table::USERS)->nullOnDelete();
        });
    }

    private function createDonors(): void
    {
        if (Schema::hasTable(Tables::DONORS)) {
            return;
        }

        Schema::create(Tables::DONORS, function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('userId')->nullable();
            $table->string('email')->nullable();
            $table->string('emailNormalized')->nullable();
            $table->string('firstName')->nullable();
            $table->string('lastName')->nullable();
            $table->string('phone', 64)->nullable();
            $table->text('address')->nullable();
            $table->text('gatewayRefs')->nullable();
            $table->bigInteger('lifetimeAmount')->default(0);
            $table->integer('donationCount')->default(0);
            $table->dateTime('firstDonationAt')->nullable();
            $table->dateTime('lastDonationAt')->nullable();
            $table->dateTime('giftAidDeclaredAt')->nullable();
            $table->dateTime('erasureRequestedAt')->nullable();
            $table->dateTime('anonymizedAt')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');

            $table->unique(['emailNormalized']);
            $table->index(['userId']);

            $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
            $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete();
        });
    }

    /**
     * Subscriptions and donations reference each other (a subscription's initial donation, a
     * donation's subscription), so both tables exist before either cross-reference is added.
     */
    private function createSubscriptionsAndDonations(): void
    {
        $newSubscriptions = ! Schema::hasTable(Tables::SUBSCRIPTIONS);

        if ($newSubscriptions) {
            Schema::create(Tables::SUBSCRIPTIONS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->char('reference', 16);
                $table->string('gateway', 64);
                $table->string('gatewaySubscriptionRef')->nullable();
                $table->string('status', 16)->default('pending');
                $table->boolean('testMode')->default(false);
                $table->integer('donorId')->nullable();
                $table->integer('campaignId')->nullable();
                $table->integer('initialDonationId')->nullable();
                $table->char('formUid', 36)->nullable();
                $table->char('fundUid', 36)->nullable();
                $table->string('frequency', 16);
                $table->char('currency', 3);
                $table->bigInteger('amount');
                $table->bigInteger('feeAmount')->default(0);
                $table->bigInteger('totalAmount');
                $table->integer('renewalCount')->default(0);
                $table->integer('failureCount')->default(0);
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('lastPaymentAt')->nullable();
                $table->dateTime('nextPaymentAt')->nullable();
                $table->dateTime('cancelledAt')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique(['reference']);
                $table->unique(['gateway', 'gatewaySubscriptionRef']);
                $table->index(['donorId']);
                $table->index(['status']);

                $table->foreign('donorId')->references('id')->on(Tables::DONORS)->nullOnDelete();
                $table->foreign('campaignId')->references('id')->on(Tables::CAMPAIGNS)->nullOnDelete();
            });
        }

        if (! Schema::hasTable(Tables::DONATIONS)) {
            Schema::create(Tables::DONATIONS, function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->char('reference', 16);
                $table->string('paymentStatus', 20)->default('pending');
                $table->string('gateway', 64);
                $table->boolean('testMode')->default(false);
                $table->integer('donorId')->nullable();
                $table->integer('userId')->nullable();
                $table->integer('campaignId')->nullable();
                $table->integer('subscriptionId')->nullable();
                $table->char('formUid', 36)->nullable();
                $table->char('fundUid', 36)->nullable();
                $table->string('frequency', 16)->default('once');
                $table->boolean('isRenewal')->default(false);
                $table->char('currency', 3);
                $table->bigInteger('amount')->default(0);
                $table->bigInteger('feeAmount')->default(0);
                $table->bigInteger('totalAmount')->default(0);
                $table->bigInteger('refundedAmount')->default(0);
                $table->char('baseCurrency', 3);
                $table->bigInteger('baseAmount')->default(0);
                $table->string('exchangeRate', 32)->default('1');
                $table->string('paymentRef')->nullable();
                $table->string('transactionRef')->nullable();
                $table->string('receiptNumber', 64)->nullable();
                $table->dateTime('receiptIssuedAt')->nullable();
                $table->dateTime('paidAt')->nullable();
                $table->dateTime('refundedAt')->nullable();
                $table->string('firstName')->nullable();
                $table->string('lastName')->nullable();
                $table->string('email')->nullable();
                $table->string('phone', 64)->nullable();
                $table->text('address')->nullable();
                $table->boolean('isAnonymous')->default(false);
                $table->text('comment')->nullable();
                $table->string('tributeType', 16)->nullable();
                $table->string('tributeName')->nullable();
                $table->string('tributeRecipientName')->nullable();
                $table->string('tributeRecipientEmail')->nullable();
                $table->text('tributeMessage')->nullable();
                $table->dateTime('tributeSentAt')->nullable();
                $table->boolean('giftAid')->default(false);
                // Kept from 5.x, where Commerce mode recorded the order and line item. Commerce
                // mode returns once Commerce 6 is released; until then these stay as history.
                $table->integer('commerceOrderId')->nullable();
                $table->integer('commerceLineItemId')->nullable();
                $table->char('ipHash', 64)->nullable();
                $table->boolean('needsReview')->default(false);
                $table->text('reviewNote')->nullable();
                $table->dateTime('anonymizedAt')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');

                $table->unique(['reference']);
                $table->unique(['gateway', 'transactionRef']);
                $table->unique(['receiptNumber']);
                $table->index(['paymentRef']);
                $table->index(['paymentStatus', 'testMode']);
                $table->index(['donorId']);
                $table->index(['campaignId']);
                $table->index(['subscriptionId']);
                $table->index(['paidAt']);
                $table->index(['ipHash']);
                $table->index(['commerceLineItemId']);

                $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
                $table->foreign('donorId')->references('id')->on(Tables::DONORS)->nullOnDelete();
                $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete();
                $table->foreign('campaignId')->references('id')->on(Tables::CAMPAIGNS)->nullOnDelete();
                $table->foreign('subscriptionId')->references('id')->on(Tables::SUBSCRIPTIONS)->nullOnDelete();
            });
        }

        if ($newSubscriptions) {
            Schema::table(Tables::SUBSCRIPTIONS, function (Blueprint $table) {
                $table->foreign('initialDonationId')->references('id')->on(Tables::DONATIONS)->nullOnDelete();
            });
        }
    }

    private function createWebhooks(): void
    {
        if (Schema::hasTable(Tables::WEBHOOKS)) {
            return;
        }

        Schema::create(Tables::WEBHOOKS, function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('gateway', 64);
            $table->string('eventId');
            $table->string('eventType', 128);
            $table->boolean('testMode')->default(false);
            $table->string('status', 16)->default('received');
            $table->integer('attempts')->default(0);
            $table->mediumText('payload')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('dateReceived');
            $table->dateTime('dateProcessed')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');

            $table->unique(['gateway', 'eventId']);
            $table->index(['status']);
        });
    }

    private function createDonationEvents(): void
    {
        if (Schema::hasTable(Tables::DONATION_EVENTS)) {
            return;
        }

        Schema::create(Tables::DONATION_EVENTS, function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('donationId');
            $table->string('type', 40);
            $table->string('fromStatus', 20)->nullable();
            $table->string('toStatus', 20)->nullable();
            $table->string('source', 16);
            $table->integer('webhookId')->nullable();
            $table->integer('userId')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->text('note')->nullable();
            $table->dateTime('dateCreated');
            $table->char('uid', 36)->default('0');

            $table->index(['donationId']);
            $table->index(['toStatus', 'dateCreated']);

            $table->foreign('donationId')->references('id')->on(Tables::DONATIONS)->cascadeOnDelete();
            $table->foreign('webhookId')->references('id')->on(Tables::WEBHOOKS)->nullOnDelete();
            $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete();
        });
    }

    private function createSupportTables(): void
    {
        if (! Schema::hasTable(Tables::RECEIPT_COUNTERS)) {
            Schema::create(Tables::RECEIPT_COUNTERS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('scope', 32);
                $table->integer('counter')->default(0);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique(['scope']);
            });
        }

        if (! Schema::hasTable(Tables::PORTAL_TOKENS)) {
            Schema::create(Tables::PORTAL_TOKENS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('donorId');
                $table->char('tokenHash', 64);
                $table->dateTime('expiresAt');
                $table->dateTime('usedAt')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique(['tokenHash']);

                $table->foreign('donorId')->references('id')->on(Tables::DONORS)->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable(Tables::GATEWAY_CACHE)) {
            Schema::create(Tables::GATEWAY_CACHE, function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('gateway', 64);
                $table->string('cacheKey');
                $table->text('value')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique(['gateway', 'cacheKey']);
            });
        }
    }
}
