import {dataSize, deadline, packTerm, periods} from './common.js';

const translate = app => (zh, en) => (app.lang || 'zh').startsWith('zh') ? zh : en;

export function billingOrderData(plan, app) {
    const t = translate(app);
    if (!plan) return '';
    if (plan.product_type === 'group') return t('仅调整权限，不含流量', 'Access only, no data included');
    const size = plan.transfer_enable + ' GB';
    return plan.product_type === 'traffic' ? size + ' · ' + packTerm(plan.traffic_validity_days, t) : size;
}

// The old progress bar and reset buttons describe the subscription alone.
export function subscriptionOnly(data) {
    return data?.billing ? {...data, ...data.billing.subscription} : data;
}

export function billingOverview(h, billing, app, router) {
    if (!billing || !(billing.access || billing.traffic_packs.length)) return null;
    const t = translate(app);
    const base = billing.subscription;
    const access = billing.access;
    const expiry = at => at ? t('到期 ', 'Expires ') + deadline(at, t) : deadline(null, t);
    const sources = billing.traffic_packs.map(pack => ({
        name: pack.name, detail: expiry(pack.expires_at), until: pack.expires_at, remaining: pack.remaining,
    }));
    if (base.plan_id) {
        const reset = base.next_reset_at && (!base.expired_at || base.next_reset_at < base.expired_at);
        sources.unshift({
            name: t('套餐流量', 'Subscription'), remaining: base.remaining,
            until: reset ? base.next_reset_at : base.expired_at,
            detail: reset ? t('重置 ', 'Resets ') + deadline(base.next_reset_at, t) : expiry(base.expired_at),
        });
    }
    sources.sort((a, b) => (a.until ?? Infinity) - (b.until ?? Infinity));
    const usable = sources.filter(s => s.remaining > 0);
    const group = access?.name || (access ? t('指定权限组', 'Assigned group')
        : base.group_id && billing.effective_group_id === base.group_id
            ? t('套餐权限', 'Subscription access')
            : billing.effective_group_id ? t('基础权限', 'Base access') : t('暂无权限', 'No access'));
    return h('section', {class: 'xb xb-overview' + (app.isDark ? ' xb-dark' : '')}, [
        h('div', {class: 'xb-row'}, [
            h('div', null, [
                h('small', null, t('流量池剩余', 'Available data')),
                h('strong', {class: 'xb-total'}, dataSize(billing.remaining)),
            ]),
            h('button', {class: 'xb-button', onClick: () => router.push('/plan')}, t('增购流量或权限', 'Buy data or access')),
        ]),
        h('div', {class: 'xb-note'}, [
            h('span', null, t('当前权限 · ', 'Access · ') + group),
            access ? h('span', null, expiry(access.expires_at)) : null,
        ]),
        ...sources.map(source => h('div', {class: 'xb-row'}, [
            h('div', null, [
                h('strong', null, source.name),
                usable.length > 1 && source === usable[0] && h('span', {class: 'xb-kicker'}, t('优先使用', 'Used first')),
                h('small', null, source.detail),
            ]),
            h('strong', null, dataSize(source.remaining)),
        ])),
    ]);
}

export function createBillingShop({h, ref, onMounted, api, router, app, user}) {
    return {
        name: 'BillingShop',
        setup() {
            const settings = app();
            const account = user();
            const t = translate(settings);
            const products = ref([]);
            const selected = ref(null);
            const period = ref('');
            const coupon = ref('');
            const submitting = ref(false);
            const accepted = ref(false);
            const failed = ref(false);

            async function load() {
                failed.value = false;
                try {
                    const {data} = await api.get('/user/plan/fetch?product_type=addons');
                    if (!Array.isArray(data)) throw new Error();
                    if (data.length) await account.getUserSubscribe();
                    products.value = data;
                } catch {
                    failed.value = true;
                }
            }
            onMounted(load);

            const prices = product => periods.filter(([, key]) => product[key] > 0);
            const money = cents => (settings.appConfig.currency_symbol || '') + (cents / 100).toFixed(2);
            const access = () => account.subscribe?.billing?.access;
            const renewing = p => access()?.plan_id === p.id && access().group_id === p.group_id && access().expires_at;
            const replacing = p => p.product_type === 'group' && access() && !renewing(p);
            const button = (text, click, primary = false) => h('button', {
                type: 'button', class: primary ? 'xb-button xb-primary' : 'xb-button',
                onClick: click, disabled: submitting.value,
            }, text);

            async function order(event) {
                event.preventDefault();
                const product = selected.value;
                if (submitting.value || !product || (replacing(product) && !accepted.value)) return;
                submitting.value = true;
                try {
                    const {data} = await api.post('/user/order/save', {
                        plan_id: product.id, period: period.value, coupon_code: coupon.value.trim() || undefined,
                        replace_access: accepted.value ? 1 : 0,
                    });
                    if (data) await router.push('/order/' + data);
                } finally {
                    submitting.value = false;
                }
            }

            function choose(p) {
                period.value = prices(p)[0][1];
                accepted.value = false;
                coupon.value = '';
                selected.value = p;
            }

            function card(p) {
                const traffic = p.product_type === 'traffic';
                const options = prices(p);
                if (!options.length || (renewing(p) && !p.renew)) return null;
                const [, first, zh, en] = options[0];
                return h('article', {key: p.id, class: 'xb-card'}, [
                    h('span', {class: 'xb-kicker'}, traffic
                        ? `${p.transfer_enable} GB · ${packTerm(p.traffic_validity_days, t)}`
                        : t('权限计划', 'Access plan')),
                    h('h3', null, p.name),
                    h('p', null, p.content || (traffic
                        ? t('追加到流量池，套餐重置时保留。', 'Added to your pool and kept on subscription reset.')
                        : t('仅调整可用节点，流量单独购买。', 'Changes node access. Data is sold separately.'))),
                    h('div', {class: 'xb-row'}, [
                        h('strong', null, money(p[first]) + (traffic ? '' : ' / ' + t(zh, en))),
                        button(renewing(p) ? t('续费', 'Renew') : t('选购', 'Choose'), () => choose(p)),
                    ]),
                ]);
            }

            function checkout(p) {
                const billing = account.subscribe.billing;
                const traffic = p.product_type === 'traffic';
                const description = traffic
                    ? `${p.transfer_enable} GB · ${packTerm(p.traffic_validity_days, t)}`
                    : renewing(p)
                        ? t('从原到期日顺延', 'Extends from') + ' · ' + deadline(access().expires_at, t)
                        : t('支付后立即生效，原套餐和流量不变。', 'Starts on payment. Your subscription and data stay unchanged.');
                return h('form', {class: 'xb-card xb-form', onSubmit: order}, [
                    h('h3', null, p.name),
                    h('p', null, description),
                    !traffic && h('label', null, [
                        t('权限时长', 'Access period'),
                        h('select', {value: period.value, onChange: e => period.value = e.target.value},
                            prices(p).map(([, key, zh, en]) => h('option', {value: key}, t(zh, en) + ' · ' + money(p[key])))),
                    ]),
                    h('label', null, [
                        t('优惠码（可选）', 'Coupon (optional)'),
                        h('input', {value: coupon.value, onInput: e => coupon.value = e.target.value}),
                    ]),
                    traffic && !billing.effective_group_id && h('p', {class: 'xb-warning'},
                        t('当前没有可用权限组。购买流量后仍需开通权限才能使用节点。', 'You also need access to use this data on nodes.')),
                    !traffic && !billing.remaining && h('p', {class: 'xb-warning'},
                        t('当前流量为零。此计划不含流量。', 'Your balance is empty. This plan does not include data.')),
                    replacing(p) && h('label', {class: 'xb-check xb-warning'}, [
                        h('input', {type: 'checkbox', required: true, checked: accepted.value,
                            onChange: e => accepted.value = e.target.checked}),
                        t('我确认立即替换现有权限，剩余时长不折抵。', 'Replace current access immediately and forfeit unused time.'),
                    ]),
                    h('div', {class: 'xb-actions'}, [
                        button(t('返回', 'Back'), () => selected.value = null),
                        h('button', {class: 'xb-button xb-primary', type: 'submit', disabled: submitting.value},
                            t('提交订单', 'Place order') + ' · ' + money(p[period.value])),
                    ]),
                ]);
            }

            return () => {
                if (failed.value) return button(t('重新加载流量包与权限', 'Retry loading data packs and access'), load);
                if (!products.value.length) return null;
                return h('section', {class: 'xb xb-shop' + (settings.isDark ? ' xb-dark' : '')}, [
                    h('h2', null, t('流量包与权限计划', 'Data packs and access')),
                    h('p', null, t('流量优先消耗最早到期的额度。权限计划到期后，恢复有效套餐权限或基础权限。',
                        'Data expiring soonest is used first. When access ends, your active subscription or base group takes over.')),
                    selected.value ? checkout(selected.value) : h('div', {class: 'xb-grid'}, products.value.map(card)),
                ]);
            };
        },
    };
}
