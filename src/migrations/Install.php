<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table as CraftTable;
use justinholtweb\sparechange\records\Table;

/**
 * The whole schema.
 *
 * Money is `bigint` minor units beside a `char(3)` currency on every row that holds an amount.
 * The idempotency keys the ledger depends on are unique indexes here, not checks in PHP:
 * `(gateway, eventId)` on webhooks, `(gateway, transactionRef)` on donations,
 * `(gateway, gatewaySubscriptionRef)` on subscriptions, `receiptNumber`, `reference`.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Install extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        return true;
    }

    public function safeDown(): bool
    {
        // donations ⇄ subscriptions point at each other, so there is no order to drop them in.
        $this->db->createCommand()->checkIntegrity(false)->execute();

        foreach ([
            Table::PORTAL_TOKENS,
            Table::DONATION_EVENTS,
            Table::DONATIONS,
            Table::SUBSCRIPTIONS,
            Table::WEBHOOKS,
            Table::RECEIPT_COUNTERS,
            Table::GATEWAY_CACHE,
            Table::DONORS,
            Table::CAMPAIGNS,
        ] as $table) {
            $this->dropTableIfExists($table);
        }

        $this->db->createCommand()->checkIntegrity(true)->execute();

        return true;
    }

    // Private Methods
    // =========================================================================

    private function createTables(): void
    {
        $this->createTable(Table::CAMPAIGNS, [
            'id' => $this->integer()->notNull(),
            'parentId' => $this->integer(),
            'ownerId' => $this->integer(),
            'formUid' => $this->char(36),
            'goalType' => $this->string(16)->notNull()->defaultValue('amount'),
            'goalAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'goalCount' => $this->integer()->notNull()->defaultValue(0),
            'startDate' => $this->dateTime(),
            'endDate' => $this->dateTime(),
            'acceptDonations' => $this->boolean()->notNull()->defaultValue(true),
            'allowFundraisers' => $this->boolean()->notNull()->defaultValue(false),
            'approveFundraisers' => $this->boolean()->notNull()->defaultValue(true),
            'story' => $this->text(),
            'raisedAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'donationCount' => $this->integer()->notNull()->defaultValue(0),
            'donorCount' => $this->integer()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[id]])',
        ]);

        $this->createTable(Table::DONORS, [
            'id' => $this->integer()->notNull(),
            'userId' => $this->integer(),
            'email' => $this->string(),
            'emailNormalized' => $this->string(),
            'firstName' => $this->string(),
            'lastName' => $this->string(),
            'phone' => $this->string(64),
            'address' => $this->text(),
            'gatewayRefs' => $this->text(),
            'lifetimeAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'donationCount' => $this->integer()->notNull()->defaultValue(0),
            'firstDonationAt' => $this->dateTime(),
            'lastDonationAt' => $this->dateTime(),
            'giftAidDeclaredAt' => $this->dateTime(),
            'erasureRequestedAt' => $this->dateTime(),
            'anonymizedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[id]])',
        ]);

        $this->createTable(Table::DONATIONS, [
            'id' => $this->integer()->notNull(),
            'reference' => $this->char(16)->notNull(),
            'paymentStatus' => $this->string(20)->notNull()->defaultValue('pending'),
            'gateway' => $this->string(64)->notNull(),
            'testMode' => $this->boolean()->notNull()->defaultValue(false),
            'donorId' => $this->integer(),
            'userId' => $this->integer(),
            'campaignId' => $this->integer(),
            'subscriptionId' => $this->integer(),
            'formUid' => $this->char(36),
            'fundUid' => $this->char(36),
            'frequency' => $this->string(16)->notNull()->defaultValue('once'),
            'isRenewal' => $this->boolean()->notNull()->defaultValue(false),
            'currency' => $this->char(3)->notNull(),
            'amount' => $this->bigInteger()->notNull()->defaultValue(0),
            'feeAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'totalAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'refundedAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'baseCurrency' => $this->char(3)->notNull(),
            'baseAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'exchangeRate' => $this->string(32)->notNull()->defaultValue('1'),
            'paymentRef' => $this->string(),
            'transactionRef' => $this->string(),
            'receiptNumber' => $this->string(64),
            'receiptIssuedAt' => $this->dateTime(),
            'paidAt' => $this->dateTime(),
            'refundedAt' => $this->dateTime(),
            'firstName' => $this->string(),
            'lastName' => $this->string(),
            'email' => $this->string(),
            'phone' => $this->string(64),
            'address' => $this->text(),
            'isAnonymous' => $this->boolean()->notNull()->defaultValue(false),
            'comment' => $this->text(),
            'tributeType' => $this->string(16),
            'tributeName' => $this->string(),
            'tributeRecipientName' => $this->string(),
            'tributeRecipientEmail' => $this->string(),
            'tributeMessage' => $this->text(),
            'tributeSentAt' => $this->dateTime(),
            'giftAid' => $this->boolean()->notNull()->defaultValue(false),
            'commerceOrderId' => $this->integer(),
            'commerceLineItemId' => $this->integer(),
            'ipHash' => $this->char(64),
            'needsReview' => $this->boolean()->notNull()->defaultValue(false),
            'reviewNote' => $this->text(),
            'anonymizedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[id]])',
        ]);

        $this->createTable(Table::DONATION_EVENTS, [
            'id' => $this->primaryKey(),
            'donationId' => $this->integer()->notNull(),
            'type' => $this->string(40)->notNull(),
            'fromStatus' => $this->string(20),
            'toStatus' => $this->string(20),
            'source' => $this->string(16)->notNull(),
            'webhookId' => $this->integer(),
            'userId' => $this->integer(),
            'amount' => $this->bigInteger(),
            'note' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::SUBSCRIPTIONS, [
            'id' => $this->primaryKey(),
            'reference' => $this->char(16)->notNull(),
            'gateway' => $this->string(64)->notNull(),
            'gatewaySubscriptionRef' => $this->string(),
            'status' => $this->string(16)->notNull()->defaultValue('pending'),
            'testMode' => $this->boolean()->notNull()->defaultValue(false),
            'donorId' => $this->integer(),
            'campaignId' => $this->integer(),
            'initialDonationId' => $this->integer(),
            'formUid' => $this->char(36),
            'fundUid' => $this->char(36),
            'frequency' => $this->string(16)->notNull(),
            'currency' => $this->char(3)->notNull(),
            'amount' => $this->bigInteger()->notNull(),
            'feeAmount' => $this->bigInteger()->notNull()->defaultValue(0),
            'totalAmount' => $this->bigInteger()->notNull(),
            'renewalCount' => $this->integer()->notNull()->defaultValue(0),
            'failureCount' => $this->integer()->notNull()->defaultValue(0),
            'startedAt' => $this->dateTime(),
            'lastPaymentAt' => $this->dateTime(),
            'nextPaymentAt' => $this->dateTime(),
            'cancelledAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::WEBHOOKS, [
            'id' => $this->primaryKey(),
            'gateway' => $this->string(64)->notNull(),
            'eventId' => $this->string()->notNull(),
            'eventType' => $this->string(128)->notNull(),
            'testMode' => $this->boolean()->notNull()->defaultValue(false),
            'status' => $this->string(16)->notNull()->defaultValue('received'),
            'attempts' => $this->integer()->notNull()->defaultValue(0),
            'payload' => $this->mediumText(),
            'error' => $this->text(),
            'dateReceived' => $this->dateTime()->notNull(),
            'dateProcessed' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::RECEIPT_COUNTERS, [
            'id' => $this->primaryKey(),
            'scope' => $this->string(32)->notNull(),
            'counter' => $this->integer()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::PORTAL_TOKENS, [
            'id' => $this->primaryKey(),
            'donorId' => $this->integer()->notNull(),
            'tokenHash' => $this->char(64)->notNull(),
            'expiresAt' => $this->dateTime()->notNull(),
            'usedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::GATEWAY_CACHE, [
            'id' => $this->primaryKey(),
            'gateway' => $this->string(64)->notNull(),
            'cacheKey' => $this->string()->notNull(),
            'value' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    private function createIndexes(): void
    {
        $this->createIndex(null, Table::CAMPAIGNS, ['parentId']);
        $this->createIndex(null, Table::CAMPAIGNS, ['ownerId']);

        $this->createIndex(null, Table::DONORS, ['emailNormalized'], true);
        $this->createIndex(null, Table::DONORS, ['userId']);

        $this->createIndex(null, Table::DONATIONS, ['reference'], true);
        $this->createIndex(null, Table::DONATIONS, ['gateway', 'transactionRef'], true);
        $this->createIndex(null, Table::DONATIONS, ['receiptNumber'], true);
        $this->createIndex(null, Table::DONATIONS, ['paymentRef']);
        $this->createIndex(null, Table::DONATIONS, ['paymentStatus', 'testMode']);
        $this->createIndex(null, Table::DONATIONS, ['donorId']);
        $this->createIndex(null, Table::DONATIONS, ['campaignId']);
        $this->createIndex(null, Table::DONATIONS, ['subscriptionId']);
        $this->createIndex(null, Table::DONATIONS, ['paidAt']);
        $this->createIndex(null, Table::DONATIONS, ['ipHash']);
        $this->createIndex(null, Table::DONATIONS, ['commerceLineItemId']);

        $this->createIndex(null, Table::DONATION_EVENTS, ['donationId']);
        $this->createIndex(null, Table::DONATION_EVENTS, ['toStatus', 'dateCreated']);

        $this->createIndex(null, Table::SUBSCRIPTIONS, ['reference'], true);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['gateway', 'gatewaySubscriptionRef'], true);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['donorId']);
        $this->createIndex(null, Table::SUBSCRIPTIONS, ['status']);

        $this->createIndex(null, Table::WEBHOOKS, ['gateway', 'eventId'], true);
        $this->createIndex(null, Table::WEBHOOKS, ['status']);

        $this->createIndex(null, Table::RECEIPT_COUNTERS, ['scope'], true);
        $this->createIndex(null, Table::PORTAL_TOKENS, ['tokenHash'], true);
        $this->createIndex(null, Table::GATEWAY_CACHE, ['gateway', 'cacheKey'], true);
    }

    private function addForeignKeys(): void
    {
        $this->addForeignKey(null, Table::CAMPAIGNS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::CAMPAIGNS, ['parentId'], Table::CAMPAIGNS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::CAMPAIGNS, ['ownerId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->addForeignKey(null, Table::DONORS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DONORS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->addForeignKey(null, Table::DONATIONS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DONATIONS, ['donorId'], Table::DONORS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::DONATIONS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::DONATIONS, ['campaignId'], Table::CAMPAIGNS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::DONATIONS, ['subscriptionId'], Table::SUBSCRIPTIONS, ['id'], 'SET NULL');

        $this->addForeignKey(null, Table::DONATION_EVENTS, ['donationId'], Table::DONATIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DONATION_EVENTS, ['webhookId'], Table::WEBHOOKS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::DONATION_EVENTS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->addForeignKey(null, Table::SUBSCRIPTIONS, ['donorId'], Table::DONORS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::SUBSCRIPTIONS, ['campaignId'], Table::CAMPAIGNS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::SUBSCRIPTIONS, ['initialDonationId'], Table::DONATIONS, ['id'], 'SET NULL');

        $this->addForeignKey(null, Table::PORTAL_TOKENS, ['donorId'], Table::DONORS, ['id'], 'CASCADE');

        Craft::info('Spare Change tables created.', 'spare-change');
    }
}
