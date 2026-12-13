<?php

namespace App\Http\Controllers;

use App\Support\CertificatePin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

final class AdminFrontendAssetController extends Controller
{
    public const UPSTREAM_ENTRY = 'assets/index-CEIYH7i8.js';

    // Keep the module alongside the upstream bundle so its relative worker URLs still resolve.
    public const ENTRY_URL = '/assets/admin/assets/exboard-certificate-pinning';

    private const UPSTREAM_SHA256 = 'f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77';

    public function __invoke(Request $request): Response
    {
        $source = public_path('assets/admin/' . self::UPSTREAM_ENTRY);
        abort_unless(is_file($source), 404);

        $script = File::get($source);
        if (hash('sha256', $script) !== self::UPSTREAM_SHA256) {
            return redirect('/assets/admin/' . self::UPSTREAM_ENTRY);
        }

        // The checksum above fixes the version of the compiled admin bundle and its component aliases.
        $script = strtr($script, [
            'Q.jsx(u8e,{placeholder:r("plan.search")'
                => 'Q.jsx(Lf,{variant:"outline",size:"sm",onClick:()=>exboardManage(),children:exboardLabel("流量包与权限","Data & access")}),Q.jsx(u8e,{placeholder:r("plan.search")',
            'Q.jsxs($st,{className:"",onSelect:()=>{lT(t.original.id)'
                => 'Q.jsx($st,{onSelect:()=>exboardManage(t.original.email),children:exboardLabel("流量池与权限","Data & access")}),Q.jsxs($st,{className:"",onSelect:()=>{lT(t.original.id)',
            'e[e.RESET_FLOW=4]="RESET_FLOW",e))(Q$t'
                => 'e[e.RESET_FLOW=4]="RESET_FLOW",e[e.TRAFFIC_PACK=5]="TRAFFIC_PACK",e[e.GROUP_ACCESS=6]="GROUP_ACCESS",e))(Q$t',
            'children:e.original?.group?.name||"-"'
                => 'children:e.original.billing?(e.original.billing.group_name||"-"):e.original?.group?.name||"-"',
            'const t=RS(e.original?.total_used),n=RS(e.original?.transfer_enable),i=e.original?.total_used/e.original?.transfer_enable*100||0'
                => 'const pool=e.original.billing??e.original,t=RS(pool.total_used),n=RS(pool.transfer_enable),i=pool.total_used/pool.transfer_enable*100||0',
            'children:RS(e.original?.transfer_enable)'
                => 'children:RS(e.original.billing?.transfer_enable??e.original.transfer_enable)',
            'r&&RD().then(({data:e})=>{l(e)})'
                => 'r&&exboardProducts().then(({data:e})=>{l(e)})',
            'RD().then(({data:e})=>h(e))'
                => 'exboardProducts().then(({data:e})=>h(e))',
            'Object.values(nqt).map(e=>Q.jsx(Lzt,{value:e,children:i('
                => 'exboardPeriods(a,o.watch("plan_id")).map(e=>Q.jsx(Lzt,{value:e,children:i(',
            'onSubmit:o.handleSubmit(t=>{zD(t).then('
                => 'onSubmit:o.handleSubmit(t=>{if(!exboardConfirmAssignment(a,t))return;zD(t).then(',
            'e.onChange(100*parseFloat(t.currentTarget.value)),className:"pr-10"'
                => 'e.onChange(Math.round(100*parseFloat(t.currentTarget.value))),className:"pr-10"',
            'K4t=(e,t)=>py({padding_scheme:' => 'K4t=(e,t)=>py({utls:_4t,padding_scheme:',
            'Q.jsx(x4t,{form:e,t:t,prefix:"tls.ech"}),Q.jsx($y,{control:e.control,name:"padding_scheme"'
                => 'Q.jsx(x4t,{form:e,t:t,prefix:"tls.ech"}),Q.jsx(y4t,{form:e,t:t}),Q.jsx($y,{control:e.control,name:"padding_scheme"',
            'Y4t=e=>py({routing:e.optional().default({})}),X4t=({form:e})=>null'
                => 'Y4t=e=>py({tls:yy().default(0),tls_settings:fy(hy()).optional(),routing:e.optional().default({})}),X4t=SocksTlsField',
            's5t=((e,t)=>({' => 's5t=((e,t)=>withCertificatePinSchemas({',
            'return Q.jsx(Zot,{children:Q.jsx(c,{form:l,t:i})})};function a5t'
                => 'return Q.jsxs(Zot,{children:[Q.jsx(c,{form:l,t:i}),Q.jsx(CertificatePinField,{form:l,t:i,type:e})]})};function a5t',
            'qL=e=>RL(UL+"/server/manage/save",e)' => 'qL=e=>RL(UL+"/server/manage/save",prepareNodeForSave(e))',
        ]);

        $requirements = json_encode(CertificatePin::TLS_REQUIREMENTS, JSON_THROW_ON_ERROR);
        $script = "const certificatePinRequirements = {$requirements};\n" . self::FORM_SCRIPT . "\n" . $script;
        $response = response($script, 200, ['Content-Type' => 'text/javascript; charset=UTF-8'])
            ->setPublic()
            ->setMaxAge(3600)
            ->setEtag(hash('sha256', $script));
        $response->isNotModified($request);

        return $response;
    }

    private const FORM_SCRIPT = <<<'JS'
        import { openBilling } from "/assets/billing/admin.js";
        import { periods as exboardPeriodList } from "/assets/billing/common.js";

        function exboardLabel(zh, en) {
            return (lL.language || "zh").startsWith("zh") ? zh : en;
        }

        function exboardManage(email) {
            return openBilling({
                email,
                label: exboardLabel,
                get: (path, params) => IL(OL() + path, {params}).then(result => result.data),
                post: (path, data) => RL(OL() + path, data).then(result => result.data),
            });
        }

        function exboardProducts() {
            return IL(OL() + "/plan/fetch", {params: {product_type: "all"}});
        }

        function exboardPeriods(products, id) {
            const plan = products.find(product => product.id === id);
            if (!plan || plan.product_type === "subscription") return Object.values(nqt);
            return exboardPeriodList.filter(([key]) => plan.prices?.[key] > 0).map(([, legacy]) => legacy);
        }

        function exboardConfirmAssignment(products, order) {
            if (products.find(product => product.id === order.plan_id)?.product_type !== "group") return true;
            order.replace_access = window.confirm(exboardLabel(
                "此订单付款后，同一权限计划将顺延，其他独立权限将被替换且不折抵。确认创建？",
                "Payment extends the same access plan or replaces different access without credit. Create this order?"
            ));
            return order.replace_access;
        }

        for (const [language, dictionary] of Object.entries(window.XBOARD_TRANSLATIONS || {})) {
            const types = dictionary.order?.type;
            if (types) {
                types.TRAFFIC_PACK = language.startsWith("zh") ? "流量包" : "Data pack";
                types.GROUP_ACCESS = language.startsWith("zh") ? "权限计划" : "Access plan";
            }
        }

        function withCertificatePinSchemas(protocols) {
            for (const type of Object.keys(certificatePinRequirements)) {
                protocols[type].schema = protocols[type].schema.extend({
                    certificate_sha256: cy().nullable().default(null),
                });
            }
            return protocols;
        }

        function supportsCertificatePin(type, settings) {
            if (!Object.hasOwn(certificatePinRequirements, type)) return false;
            const requirement = certificatePinRequirements[type];
            if (requirement === null) return true;
            const value = settings?.[requirement.field] ?? requirement.default;
            return (Number.isInteger(value) || typeof value === "string") && requirement.values.includes(String(value));
        }

        function prepareNodeForSave(node) {
            const settings = node.protocol_settings;
            if (settings?.certificate_sha256 != null && !supportsCertificatePin(node.type, settings)) {
                return {
                    ...node,
                    protocol_settings: { ...settings, certificate_sha256: null },
                };
            }
            return node;
        }

        function SocksTlsField({ form, t }) {
            return Q.jsx($y, {
                control: form.control,
                name: "tls",
                render: ({ field }) => Q.jsxs(Gy, {
                    className: "flex items-center justify-between",
                    children: [
                        Q.jsx(Zy, { children: t("dynamic_form.http.tls.label") }),
                        Q.jsx(Yy, {
                            children: Q.jsx(oZt, {
                                checked: Number(field.value) === 1,
                                onCheckedChange: (checked) => field.onChange(checked ? 1 : 0),
                            }),
                        }),
                    ],
                }),
            });
        }

        function CertificatePinField({ form, t, type }) {
            if (!Object.hasOwn(certificatePinRequirements, type)) return null;
            const requirement = certificatePinRequirements[type];
            const settings = requirement ? { [requirement.field]: form.watch(requirement.field) } : {};
            if (!supportsCertificatePin(type, settings)) {
                return form.watch("certificate_sha256") ? Q.jsx("p", {
                    className: "text-xs text-muted-foreground",
                    children: t("certificate_pin.mode_changed", "Saving with this mode will remove certificate pinning."),
                }) : null;
            }

            return Q.jsx($y, {
                control: form.control,
                name: "certificate_sha256",
                render: ({ field }) => Q.jsxs(Gy, {
                    children: [
                        Q.jsx(Zy, {
                            className: "text-[12px] font-mono text-foreground/80",
                            children: t("certificate_pin.label", "TLS certificate SHA-256"),
                        }),
                        Q.jsx(Yy, {
                            children: Q.jsx(u8e, {
                                ...field,
                                className: "font-mono text-xs",
                                value: field.value ?? "",
                                onChange: (event) => field.onChange(event.target.value || null),
                                spellCheck: false,
                                autoComplete: "off",
                                placeholder: t("certificate_pin.placeholder", "Leave blank to disable certificate pinning"),
                            }),
                        }),
                    ],
                }),
            });
        }

        for (const [language, certificatePin] of Object.entries({
            "en-US": {
                label: "TLS certificate SHA-256",
                placeholder: "Leave blank to disable certificate pinning",
                mode_changed: "Saving with this mode will remove certificate pinning.",
            },
            "zh-CN": {
                label: "TLS 证书 SHA-256 指纹",
                placeholder: "留空则不固定证书",
                mode_changed: "保存当前模式后将取消证书固定。",
            },
            "ru-RU": {
                label: "SHA-256 сертификата TLS",
                placeholder: "Оставьте пустым, чтобы не закреплять сертификат",
                mode_changed: "Сохранение этого режима отключит закрепление сертификата.",
            },
        })) {
            const server = window.XBOARD_TRANSLATIONS?.[language]?.server;
            if (server) server.certificate_pin = certificatePin;
        }
        JS;
}
