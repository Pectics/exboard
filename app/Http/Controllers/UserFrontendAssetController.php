<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

/** Connect the bundled Xboard theme to the independent-product components. */
final class UserFrontendAssetController extends Controller
{
    public const ENTRY_URL = '/theme/Xboard/assets/exboard-billing';
    private const SHA256 = '69ff1e68dd44b84f803e631367b6fc9dfd52e79d049067fa52cfa859031f20dc';

    public function __invoke(Request $request): Response
    {
        $script = File::get(base_path('theme/Xboard/assets/umi.js'));
        if (hash('sha256', $script) !== self::SHA256) {
            return redirect('/theme/Xboard/assets/umi.js');
        }

        // Aliases below belong only to the pinned Vue build. Reuse its authenticated
        // API and router so checkout, payments, and the user's session stay unchanged.
        $script = strtr($script, [
            'EX=zn({__name:"index",setup(e){const t=_N(),n=e=>jf.global.t(e),o=new qV'
                => 'ExboardShop=createBillingShop({h:Lr,ref:Et,onMounted:Dn,api:EN,router:qN,app:_N,user:BN}),EX=zn({__name:"index",setup(e){const t=_N(),n=e=>jf.global.t(e),o=new qV',
            'a=Et([]),l=Et([]);function s()'
                => 'a=Et([]),l=Et([]),hasBundles=()=>l.value.length>0;function s()',
            'Ir("div",wX,[Ir("h2",kX,'
                => 'Ir("div",wX,[Lr(ExboardShop),!hasBundles()?null:Ir("h2",kX,',
            'Lr(s,{value:r.value,"onUpdate:value":n[0]||(n[0]=e=>r.value=e),name:"plan_select"'
                => '!hasBundles()?null:Lr(s,{value:r.value,"onUpdate:value":n[0]||(n[0]=e=>r.value=e),name:"plan_select"',
            'b=ai((()=>i.subscribe)),y=ai('
                => 'b=ai((()=>subscriptionOnly(i.subscribe))),y=ai(',
            'Lr(E,{title:e.$t("我的订阅"),class:"mt-1 rounded-md md:mt-5"}'
                => 'billingOverview(Lr,b.value?.billing,It(r),It(qN)),!b.value?.plan_id&&b.value?.billing?.traffic_packs?.length?null:Lr(E,{title:e.$t("我的订阅"),class:"mt-1 rounded-md md:mt-5"}',
            't?a.value=t:qN.push("/plan")'
                => 't&&(!t.product_type||t.product_type==="subscription")?a.value=t:qN.push("/plan")',
            'oe(null==(o=l.value)?void 0:o.plan.transfer_enable)+" GB"'
                => 'oe(billingOrderData(l.value?.plan,_N()))',
        ]);
        $script = 'import {createBillingShop,billingOverview,subscriptionOnly,billingOrderData} from "/assets/billing/user.js";' . "\n" . $script;
        $response = response($script, 200, ['Content-Type' => 'text/javascript; charset=UTF-8'])
            ->setPublic()->setMaxAge(3600)->setEtag(hash('sha256', $script));
        $response->isNotModified($request);
        return $response;
    }
}
