<?php
declare(strict_types=1);

namespace Tests\PluginLocal\GdprDsar\V22\Feature;

use Tests\Support\Traits\PluginLocalTestConcerns;
use Tests\Support\zcFeatureTestCaseStore;

class GuestRedirectTest extends zcFeatureTestCaseStore
{
    use PluginLocalTestConcerns;

    public function testGuestIsSentToLogin(): void
    {
        $this->installCurrentPluginThroughInstaller(__FILE__);

        $this->browser->request('GET', HTTP_SERVER . '/index.php?main_page=gdpr_dsar');

        $this->assertStringContainsString(
            'main_page=login',
            $this->browser->getHistory()->current()->getUri()
        );
    }
}
