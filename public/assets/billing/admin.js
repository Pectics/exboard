import {dataSize, deadline, packTerm, periods} from './common.js';

// Use DOM text nodes for product descriptions, names and account data.
function element(tag, props, ...children) {
    const node = Object.assign(document.createElement(tag), props);
    node.append(...children.filter(child => child !== null && child !== false));
    return node;
}

const block = (css, ...children) => element('div', {className: css}, ...children);
const button = (text, onclick, primary = false) =>
    element('button', {type: 'button', className: 'xb-button' + (primary ? ' xb-primary' : ''), onclick}, text);
const submit = text => element('button', {type: 'submit', className: 'xb-button xb-primary'}, text);
const label = (text, input) => element('label', {}, text, input);
const input = (value, props = {}) => element('input', {value: value ?? '', ...props});
const number = (value, props) => input(value, {type: 'number', min: 1, step: 1, ...props});

export function openBilling({email, label: t, get, post}) {
    if (document.getElementById('xb-billing')) return;
    const title = t('流量池与权限', 'Data and access');
    const close = button('×', () => dialog.close());
    close.setAttribute('aria-label', t('关闭', 'Close'));
    const body = block('xb-body');
    const nav = block('xb-nav');
    const notice = block('xb-notice');
    notice.setAttribute('role', 'status');
    const dialog = element('dialog', {className: 'xb xb-admin', id: 'xb-billing'},
        block('xb-row xb-heading', element('h2', {}, title), close), nav, notice, body);
    dialog.setAttribute('aria-label', title);
    dialog.addEventListener('close', () => dialog.remove(), {once: true});
    document.body.append(dialog);
    dialog.showModal();

    let groups, config, currency;
    let busy = false;
    const groupName = id => groups.find(group => group.id === id)?.name ?? t('未指定', 'None');
    const groupSelect = (id, placeholder, required = false) => element('select', {required},
        element('option', {value: ''}, placeholder),
        ...groups.map(group => element('option', {value: group.id, selected: group.id === id}, group.name)));

    async function run(task) {
        if (busy) return;
        busy = true;
        notice.textContent = '';
        body.inert = nav.inert = true;
        try {
            await task();
        } catch (error) {
            notice.textContent = error?.message || t('操作失败，请重试。', 'Request failed. Please retry.');
        } finally {
            busy = false;
            body.inert = nav.inert = false;
        }
    }

    function form(save, ...children) {
        return element('form', {className: 'xb-form', onsubmit: event => {
            event.preventDefault();
            run(save);
        }}, ...children);
    }

    const trafficLabel = t('流量包', 'Data pack');
    const groupLabel = t('权限计划', 'Access plan');

    async function catalog() {
        const products = await get('/plan/fetch', {product_type: 'addons'});
        const rows = products.map(product => {
            const traffic = product.product_type === 'traffic';
            const info = traffic
                ? `${trafficLabel} · ${product.transfer_enable} GB · ${packTerm(product.traffic_validity_days, t)}`
                : `${groupLabel} · ${groupName(product.group_id)}`;
            const published = product.show && product.sell;
            const prices = periods.filter(([key]) => product.prices[key] > 0)
                .map(([key, , zh, en]) => currency + Number(product.prices[key]).toFixed(2)
                    + (traffic ? '' : ' / ' + t(zh, en))).join(' · ');
            const toggle = () => run(async () => {
                await post('/plan/update', {id: product.id, show: !published, sell: !published});
                await catalog();
            });
            const remove = () => run(async () => {
                if (!window.confirm(t('确认删除未上架的商品？', 'Delete this unpublished product?'))) return;
                await post('/plan/drop', {id: product.id});
                await catalog();
            });
            return block('xb-row xb-item',
                block('', element('strong', {}, product.name), element('small', {}, info), element('small', {}, prices)),
                block('xb-actions', !published && button(t('删除', 'Delete'), remove), button(t('编辑', 'Edit'), () => edit(product)),
                    button(published ? t('下架', 'Unpublish') : t('上架', 'Publish'), toggle, !published)));
        });
        body.replaceChildren(
            block('xb-actions',
                button(t('新建流量包', 'New data pack'), () => edit({product_type: 'traffic'}), true),
                button(t('新建权限计划', 'New access plan'), () => edit({product_type: 'group'}))),
            element('p', {}, t('新商品默认下架，确认价格后再上架。下架不会影响已购权益。',
                'New products start unpublished. Unpublishing never cancels an existing purchase.')),
            ...rows,
            !rows.length ? block('xb-empty', t('尚未创建独立商品', 'No independent products yet')) : ''
        );
    }

    function edit(product) {
        notice.textContent = '';
        const traffic = product.product_type === 'traffic';
        const name = input(product.name, {required: true, maxLength: 255});
        const content = element('textarea', {rows: 2, value: product.content ?? ''});
        const size = number(product.transfer_enable, {required: traffic});
        const days = number(product.traffic_validity_days, {max: 36500, placeholder: t('留空则永久有效', 'Leave blank for no expiry')});
        const group = groupSelect(product.group_id, t('选择权限组', 'Select a group'), true);
        const prices = periods.filter(([key]) => (key === 'onetime') === traffic)
            .map(([key, , zh, en]) => [key, t(zh, en), number(product.prices?.[key], {min: 0.01, max: 21474836.47, step: 0.01, required: traffic})]);
        const renew = element('input', {type: 'checkbox', checked: product.renew ?? true});

        async function save() {
            const values = Object.fromEntries(prices.filter(([, , field]) => field.value !== '')
                .map(([key, , field]) => [key, Number(field.value)]));
            if (!Object.keys(values).length) throw new Error(t('请至少设置一个价格。', 'Enter at least one price.'));
            await post('/plan/save', {
                id: product.id, product_type: product.product_type, name: name.value.trim(),
                content: content.value.trim(), prices: values,
                ...(traffic ? {transfer_enable: Number(size.value), traffic_validity_days: Number(days.value) || null}
                    : {group_id: Number(group.value), renew: renew.checked}),
            });
            await catalog();
            notice.textContent = t('商品已保存。', 'Product saved.');
        }

        body.replaceChildren(form(save,
            element('h3', {}, traffic ? trafficLabel : groupLabel),
            label(t('名称', 'Name'), name),
            traffic ? block('xb-columns', label(t('流量（GB）', 'Data (GB)'), size),
                label(t('有效天数', 'Valid for (days)'), days))
                : label(t('目标权限组', 'Target group'), group),
            label(t('商品说明', 'Description'), content),
            element('p', {}, t('价格按站点货币填写，留空的周期不出售。', 'Prices use your site currency. Leave unused periods blank.')),
            block('xb-columns xb-prices', ...prices.map(([, text, field]) => label(text, field))),
            !traffic && element('label', {className: 'xb-check'}, renew, t('允许续费', 'Allow renewal')),
            block('xb-actions', button(t('返回', 'Back'), () => run(catalog)), submit(t('保存商品', 'Save product')))));
    }

    function defaults() {
        const select = groupSelect(config.default_group_id, t('不提供基础权限', 'No base access'));
        body.replaceChildren(form(async () => {
            const id = Number(select.value) || null;
            await post('/config/save', {default_group_id: id});
            config.default_group_id = id;
            notice.textContent = t('基础组已保存。', 'Base group saved.');
        },
        label(t('基础权限组', 'Base group'), select),
        element('p', {}, t('独立权限到期后优先恢复仍有效的套餐组。没有有效套餐组时，持有流量的用户可以使用基础组节点。留空则需要额外开通权限。',
            'An active subscription takes over when access ends. Without one, users with data can use base nodes. Leave blank to require separate access.')),
        block('xb-actions', submit(t('保存基础组', 'Save base group')))));
    }

    async function users() {
        const query = input(email, {required: true, placeholder: t('用户邮箱', 'Account email')});
        const details = block('xb-detail');
        async function lookup() {
            details.replaceChildren();
            email = query.value.trim();
            const account = await get('/user/billing', {email});
            const b = account.billing;
            const access = b.access;
            const group = groupSelect(access?.group_id, t('跟随套餐或基础组', 'Subscription or base group'));
            const end = input('', {type: 'datetime-local', step: 1});
            if (access?.expires_at) {
                const date = new Date(access.expires_at * 1000);
                end.value = new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 19);
            }
            group.onchange = () => { end.disabled = !group.value; };
            group.onchange();

            async function save() {
                if (access?.plan_id && !window.confirm(t('这会替换已购权限计划，确定继续？', 'Replace the purchased access plan?'))) return;
                await post('/user/setAccess', {
                    id: account.id, group_id: Number(group.value) || null,
                    expires_at: group.value && end.value ? Math.floor(new Date(end.value).getTime() / 1000) : null,
                });
                await lookup();
                notice.textContent = t('权限已更新，用户流量保持不变。', 'Access updated. Data unchanged.');
            }
            details.replaceChildren(
                block('xb-row xb-item',
                    block('', element('strong', {}, account.email),
                        element('small', {}, t('当前权限组', 'Current group') + ' · ' + groupName(b.effective_group_id)),
                        access && element('small', {}, (access.name || t('手动指定', 'Assigned')) + ' · ' + deadline(access.expires_at, t))),
                    element('strong', {}, t('剩余 ', 'Remaining ') + dataSize(b.remaining))),
                ...(b.subscription.plan_id ? [block('xb-row', t('套餐剩余', 'Subscription data'),
                    element('strong', {}, dataSize(b.subscription.remaining)))] : []),
                ...b.traffic_packs.map(pack => block('xb-row', block('', pack.name, element('small', {}, deadline(pack.expires_at, t))),
                    element('strong', {}, dataSize(pack.remaining)))),
                form(save, block('xb-columns', label(t('独立权限组', 'Access override'), group),
                    label(t('到期时间（本地时间）', 'Expiry (local time)'), end)),
                element('p', {}, t('留空则长期有效。选择跟随套餐或基础组可撤销独立权限。', 'Leave the date blank for permanent access. Select the first option to remove the override.')),
                block('xb-actions', submit(t('保存权限', 'Save access')))));
        }
        body.replaceChildren(form(lookup, block('xb-search', query, submit(t('查询用户', 'Find user')))), details);
        if (email) await lookup();
    }

    const tabs = [[t('独立商品', 'Products'), catalog], [t('基础组', 'Base group'), defaults], [t('用户权限', 'User access'), users]];
    async function changeTab(current) {
        nav.replaceChildren(...tabs.map(([text, render]) => {
            const tab = button(text, () => run(() => changeTab(render)));
            tab.setAttribute('aria-pressed', String(render === current));
            return tab;
        }));
        await current();
    }
    return run(async () => {
        body.textContent = t('正在加载…', 'Loading…');
        const [list, settings, site] = await Promise.all([get('/server/group/fetch'), get('/config/fetch', {key: 'subscribe'}),
            get('/config/fetch', {key: 'site'})]);
        groups = list;
        config = settings.subscribe;
        currency = site.site.currency_symbol || '';
        await changeTab(email ? users : catalog);
    });
}
