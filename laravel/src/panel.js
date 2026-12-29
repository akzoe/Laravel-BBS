(() => {
    'use strict';
    const root = document.getElementById('knowledge');
    const base = root.dataset.root;
    const platform = base === '/api/v1';
    const panel = root.querySelector('.kb-panel');
    const message = root.querySelector('.kb-status');
    const tabs = root.querySelectorAll('[data-tab]');
    const statuses = {normal:'已公开', reviewing:'待审核', rejected:'未通过', deleted:'回收站'};
    const flags = {is_sticky:'置顶', is_essence:'精华', is_locked:'锁定回复'};
    let csrf, site, endpoint, categories, tab = 'settings';
    let filters = {status:'', category_id:'', search:'', page:1};
    let editing = false;

    function node(tag, text, className) {
        const el = document.createElement(tag);
        if (text !== undefined) el.textContent = text;
        if (className) el.className = className;
        return el;
    }

    function report(text, error = false) {
        message.setAttribute('role', error ? 'alert' : 'status');
        message.textContent = text;
    }

    async function run(task) {
        if (root.inert) return;
        root.inert = true;
        root.setAttribute('aria-busy', 'true');
        report('正在处理…');
        try {
            await task();
            if (message.textContent === '正在处理…') report('');
        } catch (error) {
            report(error.message, true);
            message.scrollIntoView({block:'nearest'});
        } finally {
            root.inert = false;
            root.removeAttribute('aria-busy');
        }
    }

    function button(label, action, style) {
        const el = node('button', label, style);
        el.type = 'button';
        el.onclick = () => run(action);
        return el;
    }

    function select(name, options, current) {
        const el = node('select');
        el.name = name;
        for (const [value, label] of options) el.add(new Option(label, value, false, String(current) === String(value)));
        return el;
    }

    async function request(path, method = 'GET', data) {
        const response = await fetch(path, {
            method, credentials:'same-origin', cache:'no-store',
            headers: data ? {'Content-Type':'application/json', 'X-CSRF-Token':csrf} : {},
            body: data ? JSON.stringify(data) : undefined
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || '操作失败，请刷新后核对。');
        return result;
    }

    function row(title, detail, ...actions) {
        const el = node('div', undefined, 'kb-row');
        const controls = node('div', undefined, 'kb-actions');
        controls.append(...actions);
        el.append(node('strong', title), node('span', detail), controls);
        panel.append(el);
    }

    function sitePath() {
        return platform ? base + '/sites/' + site.value : base;
    }

    async function save(path, method, values) {
        await request(path, method, values);
        editing = false;
        panel.replaceChildren();
        try {
            await load();
            report('已保存。');
        } catch {
            report('写入已完成。列表刷新失败，请重新打开页面核对。', true);
        }
    }

    function editor(title, record, fields, submit, options = {}) {
        const form = node('form');
        const heading = node('h3', title);
        const buttons = node('div', undefined, 'kb-actions');
        const ok = node('button', submit, options.danger ? 'danger' : 'primary');
        ok.type = 'submit';
        buttons.append(ok, button('取消', load));
        form.append(heading);
        if (options.note) form.append(node('p', options.note));
        for (const [name, label, type, required, limit] of fields) {
            const wrap = node('label', label);
            const value = record[name] ?? '';
            let input;
            if (type === 'flag') {
                input = select(name, [['0','关闭'], ['1','开启']], Number(value));
            } else if (type === 'category') {
                input = select(name, [['','请选择已启用的栏目'], ...categories.filter(c => +c.is_active).map(c => [c.id,c.name])], value);
            } else {
                input = node(type === 'area' ? 'textarea' : 'input');
                if (type === 'area') input.rows = name === 'content' ? 12 : 4;
                else input.type = type;
                input.value = value;
                if (limit) input.maxLength = limit;
            }
            input.required = !!required;
            input.name = name;
            wrap.append(input);
            form.append(wrap);
        }
        form.append(buttons);
        form.onsubmit = event => {
            event.preventDefault();
            run(async () => {
                const data = Object.fromEntries(new FormData(form));
                for (const [name, , type] of fields) {
                    if (type === 'flag') data[name] = data[name] === '1';
                    if (type === 'number' || type === 'category') data[name] = Number(data[name]);
                }
                if (record.version) data.version = record.version;
                if (options.key) data.key = options.key;
                const suffix = record.version ? '/' + (record.key ?? record.id) : '';
                await save(endpoint + suffix + (options.restore ? '/restore' : ''),
                    options.danger ? 'DELETE' : options.restore || !record.version ? 'POST' : 'PATCH', data);
            });
        };
        editing = true;
        panel.replaceChildren(form);
        panel.scrollIntoView({block:'nearest'});
    }

    function remove(name, item) {
        const restore = item.status === 'deleted';
        const action = restore ? '恢复并公开' : tab === 'threads' ? '移入回收站' : '删除';
        const note = restore ? '恢复后所有访客均可阅读公开正文。' : tab === 'categories'
            ? '只能删除空栏目。删除后不能恢复。' : tab === 'settings'
                ? '删除后使用站点默认值。' : '正文和回复将不再公开，稍后可从回收站恢复。';
        editor(action + ' · ' + name, item, [], '确认' + action, {note, restore, danger:!restore});
    }

    async function settingsList() {
        const result = await request(endpoint);
        panel.replaceChildren(node('h3', '站点设置 · ' + (result.settings.site_name?.value || result.site)));
        for (const [key, label] of Object.entries(result.available)) {
            const record = result.settings[key];
            const value = record?.value;
            const type = key === 'sales_enabled' ? 'flag' : key === 'site_description' ? 'area' : 'text';
            const required = result.required.includes(key);
            const actions = [button(record ? '修改' : '新增', () =>
                editor(label, record || {}, [['value', label, type, required]], '保存设置', {key:record ? null : key}))];
            if (record && !required) actions.push(button('删除', () => remove(label, record), 'danger'));
            row(label, !record ? '未设置' : type === 'flag' ? (value ? '已开启' : '已关闭') : value || '空值', ...actions);
        }
    }

    async function editItem(id, deleting = false) {
        const item = id ? await request(endpoint + '/' + id) : {is_active:1, sort_order:0};
        if (deleting) return remove(item.name || item.title, item);
        if (tab === 'categories') {
            editor(id ? '编辑栏目' : '新增栏目', item, [
                ['name','栏目名称','text',true,128], ['slug','栏目标识（小写字母、数字和连字符）','text',true,96],
                ['is_active','启用栏目','flag'], ['sort_order','排序值（小的在前）','number',true],
                ['description','栏目说明','area'], ['seo_title','搜索引擎标题','text',false,255],
                ['seo_description','搜索引擎描述','area']
            ], '保存栏目');
        } else {
            editor(id ? '编辑内容' : '新增内容', item, [
                ['category_id','所属栏目','category',true], ['title','标题','text',true,200],
                ['content','公开正文（Markdown，至少 10 个字符）','area',true],
                ['hidden_content','隐藏正文（回复后可见）','area'], ['tags','标签','text',false,500],
                ...Object.entries(flags).map(([key,label]) => [key,label,'flag'])
            ], id ? '保存修改' : '立即发布', {note:id ? '保存后保留原作者和审核状态。' : '发布后，公开正文立即对访客可见。'});
        }
    }

    function categoryList() {
        panel.replaceChildren(button('新增栏目', () => editItem(), 'primary'));
        for (const c of categories) {
            row(c.name, c.slug + ' · ' + (+c.is_active ? '已启用' : '已停用') + ' · 排序 ' + c.sort_order + ' · ' + c.total + ' 篇',
                button('编辑', () => editItem(c.id)), button('删除', () => editItem(c.id, true), 'danger'));
        }
        if (!categories.length) panel.append(node('p', '还没有栏目，请先新增栏目。'));
    }

    async function threadList() {
        const result = await request(endpoint + '?' + new URLSearchParams(filters));
        if (result.page > result.pages) {
            filters.page = result.pages;
            return threadList();
        }
        const bar = node('form', undefined, 'kb-bar');
        const query = node('input');
        query.type = 'search';
        query.name = 'search';
        query.maxLength = 100;
        query.value = filters.search;
        query.placeholder = '搜索标题';
        query.setAttribute('aria-label', '搜索标题');
        const category = select('category_id', [['','全部栏目'], ...categories.map(c => [c.id,c.name])], filters.category_id);
        const status = select('status', [['','全部在库状态'], ...Object.entries(statuses)], filters.status);
        category.setAttribute('aria-label','栏目');
        status.setAttribute('aria-label','状态');
        bar.append(query, category, status, node('button','筛选'), button('新增内容', () => editItem(), 'primary'));
        bar.onsubmit = event => {
            event.preventDefault();
            filters = {...Object.fromEntries(new FormData(bar)), page:1};
            run(load);
        };
        panel.replaceChildren(bar);
        for (const t of result.threads) {
            const controls = t.status === 'deleted' ? [] : [button('编辑', () => editItem(t.id))];
            controls.push(button(t.status === 'deleted' ? '恢复' : '删除', () => editItem(t.id, true), 'danger'));
            row(t.title, t.category_name + ' · ' + statuses[t.status] + ' · ' + t.updated_at, ...controls);
        }
        if (!result.threads.length) panel.append(node('p', '没有符合条件的内容。'));
        const nav = node('div', undefined, 'kb-bar');
        nav.append(node('span', '共 ' + result.total + ' 篇 · 第 ' + result.page + ' / ' + result.pages + ' 页'));
        for (const [label, delta] of [['上一页',-1], ['下一页',1]]) {
            const next = result.page + delta;
            if (next > 0 && next <= result.pages) nav.append(button(label, () => {filters.page = next; return load();}));
        }
        panel.append(nav);
    }

    async function load() {
        editing = false;
        endpoint = sitePath() + '/' + tab;
        panel.replaceChildren();
        for (const el of tabs) el.setAttribute('aria-pressed', String(el.dataset.tab === tab));
        if (tab === 'settings') return settingsList();
        categories = (await request(sitePath() + '/categories')).categories;
        if (tab === 'categories') return categoryList();
        return threadList();
    }

    function discard() {
        return !editing || confirm('离开后将放弃未保存的修改，确定继续吗？');
    }

    run(async () => {
        csrf = (await request(base + '/session')).csrf;
        if (platform) {
            const result = await request(base + '/sites');
            const selected = new URLSearchParams(location.search).get('site');
            site = select('site', result.sites.map(s => [s,s]), selected);
            site.setAttribute('aria-label','选择知识库站点');
            let previous = site.value;
            site.onchange = () => {
                if (!discard()) { site.value = previous; return; }
                previous = site.value;
                filters = {status:'', category_id:'', search:'', page:1};
                const url = new URL(location.href);
                url.searchParams.set('site', site.value);
                history.replaceState(null, '', url);
                run(load);
            };
            root.querySelector('#kb-site').append(site);
            if (Object.keys(result.site_errors).length) {
                root.querySelector('#kb-site').append(' 部分站点不可用，请查看站点总览。');
            }
        }
        for (const el of tabs) el.onclick = () => {
            if (!discard()) return;
            tab = el.dataset.tab;
            run(load);
        };
        await load();
    });
})();
