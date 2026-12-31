<?php
declare(strict_types=1);

namespace Tests\PluginLocal\GdprDsar\V22\Feature;

use Tests\Support\Database\TestDb;
use Tests\Support\Traits\PluginLocalTestConcerns;
use Tests\Support\zcFeatureTestCaseStore;

class GdprDsarStorefrontTest extends zcFeatureTestCaseStore
{
    use PluginLocalTestConcerns;

    private const PAGE = '/index.php?main_page=gdpr_dsar';

    public function setUp(): void
    {
        parent::setUp();
        $this->installCurrentPluginThroughInstaller(__FILE__);

        // The plugin's tables outlive the database reload, so clear what earlier test files left.
        foreach (['gdpr_dsar_exports', 'gdpr_dsar_audit_log', 'gdpr_dsar_requests', 'gdpr_consent_events'] as $table) {
            TestDb::pdo()->exec('DELETE FROM ' . DB_PREFIX . $table);
        }
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $this->visit(self::PAGE);

        $this->assertStringContainsString('main_page=login', $this->browser->getHistory()->current()->getUri());
    }

    public function testLoggedInCustomerSeesDsarRequestPage(): void
    {
        $this->createCustomerAccountOrLogin('florida-basic1');

        $page = $this->visit(self::PAGE);
        $this->assertStringContainsString('GDPR / DSAR Requests', $page);
        $this->assertStringContainsString('Accept Current Privacy Policy', $page);
        $this->assertStringContainsString('Export my personal data', $page);
        $this->assertStringContainsString('Erase/anonymize my personal data', $page);
        $this->assertStringContainsString('No requests submitted yet.', $page);
    }

    public function testCustomerAcceptsPolicyAndSubmitsExportRequest(): void
    {
        $profile = $this->createCustomerAccountOrLogin('florida-basic2');
        $customerId = $this->getCustomerIdFromEmail($profile['email_address']);
        $this->assertNotNull($customerId);
        $this->disableDsarEmails();

        $page = $this->visit(self::PAGE);
        $this->assertStringContainsString('Accept Current Privacy Policy', $page);

        $form = $this->browser->getCrawler()->filter('input[name="accept_policy"]')->closest('form')->form();
        $this->browser->submit($form);
        $this->assertStringContainsString('Privacy policy acceptance has been recorded.', $this->content());
        $this->assertSame(1, $this->countConsentEvents((int)$customerId));

        $form = $this->browser->getCrawler()->filter('button[name="submit_request"]')->form();
        $this->browser->submit($form, [
            'request_type' => 'export',
            'request_notes' => 'Please send my personal data export.',
        ]);
        $this->assertStringContainsString('Your request was submitted successfully.', $this->content());
        $this->assertStringContainsString('export', $this->content());
        $this->assertStringContainsString('submitted', $this->content());

        $requestId = $this->latestRequestId((int)$customerId);
        $this->assertNotNull($requestId);
        $this->assertSame(1, $this->countAuditEvents((int)$requestId, (int)$customerId, 'submit_export'));
    }

    public function testExpiredExportIsPurgedOnPageLoad(): void
    {
        $profile = $this->createCustomerAccountOrLogin('US-not-florida-basic');
        $customerId = $this->getCustomerIdFromEmail($profile['email_address']);
        $this->assertNotNull($customerId);

        $requestId = $this->seedCompletedExportRequest((int)$customerId, $profile['email_address']);
        $exportFile = $this->seedExpiredExport($requestId, (int)$customerId);
        $this->assertFileExists($exportFile);
        $this->assertSame(1, $this->countExportRows($requestId));

        $this->assertStringContainsString('GDPR / DSAR Requests', $this->visit(self::PAGE));

        clearstatcache();
        $this->assertFileDoesNotExist($exportFile);
        $this->assertSame(0, $this->countExportRows($requestId));
    }

    private function visit(string $url): string
    {
        $this->browser->request('GET', HTTP_SERVER . $url);
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode(), $url);

        return $this->content();
    }

    private function content(): string
    {
        return (string)$this->browser->getResponse()->getContent();
    }

    private function disableDsarEmails(): void
    {
        TestDb::update(
            DB_PREFIX . 'configuration',
            ['configuration_value' => 'false'],
            'configuration_key IN (:customerEmails, :adminEmails)',
            [
                ':customerEmails' => 'GDPR_DSAR_SEND_CUSTOMER_EMAILS',
                ':adminEmails' => 'GDPR_DSAR_NOTIFY_ADMIN_NEW_REQUEST',
            ]
        );
    }

    private function countConsentEvents(int $customerId): int
    {
        return (int) TestDb::selectValue(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'gdpr_consent_events WHERE customers_id = :customerId AND consent_type = :consentType',
            [
                ':customerId' => $customerId,
                ':consentType' => 'privacy_policy',
            ]
        );
    }

    private function latestRequestId(int $customerId): ?int
    {
        $requestId = TestDb::selectValue(
            'SELECT request_id FROM ' . DB_PREFIX . 'gdpr_dsar_requests WHERE customers_id = :customerId AND request_type = :requestType AND status = :status ORDER BY request_id DESC LIMIT 1',
            [
                ':customerId' => $customerId,
                ':requestType' => 'export',
                ':status' => 'submitted',
            ]
        );

        return $requestId === null ? null : (int) $requestId;
    }

    private function countAuditEvents(int $requestId, int $customerId, string $actionKey): int
    {
        return (int) TestDb::selectValue(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'gdpr_dsar_audit_log WHERE request_id = :requestId AND customers_id = :customerId AND action_key = :actionKey',
            [
                ':requestId' => $requestId,
                ':customerId' => $customerId,
                ':actionKey' => $actionKey,
            ]
        );
    }

    private function seedCompletedExportRequest(int $customerId, string $email): int
    {
        return TestDb::insert(DB_PREFIX . 'gdpr_dsar_requests', [
            'customers_id' => $customerId,
            'customer_email_snapshot' => $email,
            'request_type' => 'export',
            'status' => 'completed',
            'request_source' => 'account',
            'request_notes' => 'Completed export with expired download.',
            'date_submitted' => date('Y-m-d H:i:s', strtotime('-10 days')),
            'date_processed' => date('Y-m-d H:i:s', strtotime('-9 days')),
            'last_updated' => date('Y-m-d H:i:s', strtotime('-9 days')),
        ]);
    }

    private function seedExpiredExport(int $requestId, int $customerId): string
    {
        $exportDir = ROOTCWD . 'cache/gdpr_dsar_exports';
        if (!is_dir($exportDir)) {
            mkdir($exportDir, 0775, true);
        }

        $filePath = $exportDir . '/expired-export-' . $requestId . '.zip';
        file_put_contents($filePath, 'expired export placeholder');

        TestDb::insert(DB_PREFIX . 'gdpr_dsar_exports', [
            'request_id' => $requestId,
            'customers_id' => $customerId,
            'download_token' => bin2hex(random_bytes(24)),
            'file_path' => $filePath,
            'file_size' => filesize($filePath),
            'file_checksum' => hash_file('sha256', $filePath),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'download_count' => 0,
            'date_created' => date('Y-m-d H:i:s', strtotime('-9 days')),
        ]);

        return $filePath;
    }

    private function countExportRows(int $requestId): int
    {
        return (int) TestDb::selectValue(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'gdpr_dsar_exports WHERE request_id = :requestId',
            [':requestId' => $requestId]
        );
    }
}
