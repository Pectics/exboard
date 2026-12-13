<?php

namespace Tests\Feature\Billing;

use App\Http\Controllers\AdminFrontendAssetController;
use App\Http\Controllers\UserFrontendAssetController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingFrontendTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_theme_mounts_store_and_balances_without_replacing_the_checkout(): void
    {
        $response = $this->get(UserFrontendAssetController::ENTRY_URL)->assertOk();
        $this->assertContainsOnce($response->getContent(), [
            'from "/assets/billing/user.js"',
            'ExboardShop=createBillingShop(',
            'Lr(ExboardShop)',
            'subscriptionOnly(i.subscribe)',
            'billingOverview(Lr,b.value?.billing',
            'billingOrderData(l.value?.plan',
            'hasBundles=()=>l.value.length>0',
            't.product_type==="subscription"',
        ]);
        $this->get(UserFrontendAssetController::ENTRY_URL, [
            'If-None-Match' => $response->headers->get('ETag'),
        ])->assertStatus(304);
    }

    public function test_pinned_admin_bundle_mounts_billing_and_preserves_certificate_fields(): void
    {
        if (!is_file(public_path('assets/admin/manifest.json'))) {
            $this->markTestSkipped('The optional admin distribution submodule is not initialized.');
        }
        $response = $this->get(AdminFrontendAssetController::ENTRY_URL)->assertOk();
        $this->assertContainsOnce($response->getContent(), [
            'from "/assets/billing/admin.js"',
            'onClick:()=>exboardManage()',
            'exboardManage(t.original.email)',
            'e.TRAFFIC_PACK=5',
            'e.GROUP_ACCESS=6',
            'exboardPeriods(a,o.watch("plan_id"))',
            'exboardConfirmAssignment(a,t)',
            'const pool=e.original.billing??e.original',
            'Q.jsx(CertificatePinField,',
        ]);
    }

    private function assertContainsOnce(string $script, array $fragments): void
    {
        foreach ($fragments as $fragment) {
            $this->assertSame(1, substr_count($script, $fragment), "Expected exactly one mount: {$fragment}");
        }
    }
}
