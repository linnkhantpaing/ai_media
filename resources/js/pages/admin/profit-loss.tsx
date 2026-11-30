import { Head, Link } from '@inertiajs/react';
import { useMemo, useState, type FormEvent, type ReactNode } from 'react';
import AppLayout from '@/layouts/app-layout';
import { StudioIcon, type IconName } from '@/components/studio-icon';
import { MediaDialog, SelectField } from '@/components/media-workflow';
import { mediaApi, MediaApiError } from '@/lib/media-api';
import { useToast } from '@/lib/toast';
import { useProfitText } from '@/lib/profit-loss-i18n';
import '../../../css/revenue.css';
import '../../../css/processing-report.css';
import '../../../css/ai-costs.css';
import '../../../css/profit-loss.css';

type Money = { package_revenue: number; topup_revenue: number; refunds: number; revenue: number; ai_paid: number; ai_free: number; ai_check: number; storage: number; variable: number; fixed: number; net: number; margin: number | null };
type Partner = { id: string; name: string; percent: number };
type Expense = { id: number; name: string; category: string; amount: number; currency: string; amount_mmk: number; recurrence: 'monthly' | 'once'; starts_on: string; ends_on: string | null; active: boolean; note: string | null };
type Payout = { id: number; partner_id: string; partner_name: string; amount_mmk: number; paid_on: string; note: string | null };
type Report = {
    range: { from: string; to: string; months: number; timezone: string; current: string; preset: string };
    summary: Money; months: (Money & { month: string })[]; expense_by_category: { category: string; mmk: number }[];
    customers: { paid: number; free: number; revenue_per_paid: number | null; ai_per_paid: number | null; ai_per_free: number | null };
    packages: { name: string; topup: boolean; payments: number; customers: number; revenue_mmk: number }[];
    shares: { net: number; reserve: number; distributable: number; partners: (Partner & { mmk: number })[] };
    partners: { since: string; net: number; reserve: number; distributable: number; items: (Partner & { mmk: number; paid: number; available: number })[] };
    share_settings: { revision: number; reserve_percent: number; partners: Partner[] };
    expenses: Expense[]; payouts: Payout[];
    warnings: { missing_models: string[]; rates_missing: boolean; unconverted: string[] };
    categories: string[]; currencies: string[];
};
type Endpoints = { index: string; expenses: string; expense: string; shares: string; payouts: string; payout: string; costs: string; revenue: string };
type Filters = { range: string; from: string; to: string };

const categoryIcon: Record<string, IconName> = { server: 'server', domain: 'globe', mail: 'mail', marketing: 'sparkles', salary: 'users', other: 'layers' };

export default function ProfitLoss({ report: initial, endpoints }: { report: Report; endpoints: Endpoints }) {
    const { t, lang } = useProfitText();
    const toast = useToast();
    const [report, setReport] = useState(initial);
    const [filters, setFilters] = useState<Filters>({ range: initial.range.preset, from: initial.range.from, to: initial.range.to });
    const [busy, setBusy] = useState(false);
    const [dialog, setDialog] = useState<'expenses' | 'partners' | 'payout' | null>(null);
    const [confirm, setConfirm] = useState<{ text: string; run: () => Promise<void> } | null>(null);
    const [hover, setHover] = useState<number | null>(null);

    const mmk = (value: number) => new Intl.NumberFormat(lang, { maximumFractionDigits: value !== 0 && Math.abs(value) < 10 ? 2 : 0 }).format(value) + ' Ks';
    const short = (value: number) => new Intl.NumberFormat(lang, { notation: Math.abs(value) >= 100000 ? 'compact' : 'standard', maximumFractionDigits: Math.abs(value) >= 100000 ? 1 : 0 }).format(value);
    const monthLabel = (key: string, long = false) => new Intl.DateTimeFormat(lang, { month: long ? 'long' : 'short', year: long || report.range.months > 12 ? 'numeric' : undefined }).format(new Date(key + '-01T00:00:00'));
    const percent = (value: number | null) => (value === null ? '—' : value.toFixed(1) + '%');

    async function load(next: Filters = filters) {
        if (next.range === 'custom' && (!next.from || !next.to)) return;
        setBusy(true);
        try {
            const query = new URLSearchParams({ range: next.range, ...(next.range === 'custom' ? { from: next.from, to: next.to } : {}) });
            const data = await mediaApi<Report>(endpoints.index + '?' + query, 'GET');
            setReport(data);
        } catch (error) {
            toast.error(error instanceof MediaApiError && error.status === 422 ? Object.values(error.fields).flat()[0] ?? t('error') : t('error'));
        } finally { setBusy(false); }
    }
    function change(next: Filters) { setFilters(next); void load(next); }
    async function act(run: () => Promise<unknown>, message = t('saved')) {
        await run();
        toast.success(message);
        await load();
    }

    const s = report.summary;
    const profit = s.net >= 0;
    const maxBar = Math.max(1, ...report.months.map((m) => Math.max(m.revenue, m.variable + m.fixed)));
    const ticks = [0, 0.5, 1].map((share) => maxBar * share);
    const stat = (key: string, icon: IconName, label: string, value: string, hint: ReactNode, tone: string) => <article className={'ac-kpi ' + tone} key={key}><header><span className="ac-kpi-icon"><StudioIcon name={icon} /></span><h2>{label}</h2></header><strong title={value}>{value}</strong><small>{hint}</small></article>;
    const line = (label: string, value: number, kind: 'item' | 'minus' | 'total' | 'cost' = 'item', icon?: IconName) => <div className={'pl-line is-' + kind}><span>{icon && <StudioIcon name={icon} />}{label}</span><b>{kind === 'minus' || kind === 'cost' ? (value > 0 ? '− ' : '') + mmk(value) : mmk(value)}</b></div>;
    const hasPartners = report.share_settings.partners.length > 0;

    return <AppLayout area="admin" frame="preferences" adminPage="profitLoss" breadcrumbLabel={t('title')}><Head title={t('title')} /><section className="rv-page pr-page ac-page pl-page">
        <header className="rv-page-heading"><div className="rv-title"><span className="rv-title-icon"><StudioIcon name="bar-chart" /></span><div><h1>{t('title')}</h1><p>{t('subtitle')}</p></div></div>
            <div className="rv-heading-actions"><button type="button" className="media-button" onClick={() => setDialog('expenses')}><StudioIcon name="receipt" />{t('expenses')}</button><button type="button" className="media-button" onClick={() => setDialog('partners')}><StudioIcon name="users" />{t('partnersBtn')}</button><button type="button" className="media-button primary" disabled={busy} onClick={() => void load()}><StudioIcon name="refresh" className={busy ? 'accounts-refresh-spin' : ''} />{t('refresh')}</button></div></header>

        <div className="pl-filters">
            <SelectField label={t('range')} value={filters.range} options={['this', '3', '6', '12', 'year', 'custom'].map((value) => ({ value, label: t('r_' + value) }))} onChange={(value) => change({ ...filters, range: value, from: value === 'custom' ? report.range.from : filters.from, to: value === 'custom' ? report.range.to : filters.to })} />
            {filters.range === 'custom' && <div className="pl-months"><label><span>{t('from')}</span><input type="month" value={filters.from} max={filters.to || report.range.current} onChange={(event) => change({ ...filters, from: event.target.value })} /></label><StudioIcon name="arrow" /><label><span>{t('to')}</span><input type="month" value={filters.to} min={filters.from} max={report.range.current} onChange={(event) => change({ ...filters, to: event.target.value })} /></label></div>}
            <span className="ac-range-label"><StudioIcon name="calendar" />{monthLabel(report.range.from, true)} → {monthLabel(report.range.to, true)} · {t('timesIn', { zone: report.range.timezone })}</span>
        </div>

        {report.warnings.rates_missing && <p className="ac-notice is-warn"><StudioIcon name="alert" /><span>{t('ratesMissing', { currencies: report.warnings.unconverted.join(', ') })}</span><Link className="media-button" href={endpoints.costs}>{t('openCosts')}</Link></p>}
        {report.warnings.missing_models.length > 0 && <p className="ac-notice"><StudioIcon name="info" /><span>{t('missingModels', { models: report.warnings.missing_models.join(', ') })}</span><Link className="media-button" href={endpoints.costs}>{t('openCosts')}</Link></p>}

        <div className={'ac-kpis pl-kpis' + (busy ? ' is-loading' : '')}>
            {stat('revenue', 'credit-card', t('revenue'), mmk(s.revenue), t('revenueHint', { count: report.customers.paid }), 'is-mint')}
            {stat('variable', 'sparkles', t('variable'), mmk(s.variable), t('variableHint', { ai: mmk(s.ai_paid + s.ai_free + s.ai_check), storage: mmk(s.storage) }), 'is-violet')}
            {stat('fixed', 'receipt', t('fixed'), mmk(s.fixed), t('fixedHint'), 'is-sky')}
            {stat('net', profit ? 'chart' : 'alert', t(profit ? 'net' : 'loss'), mmk(s.net), s.margin === null ? t('noRevenue') : t('margin', { value: percent(s.margin) }), profit ? 'is-mint pl-net' : 'is-red pl-net')}
        </div>

        <div className="pl-grid">
            <section className="rv-panel ac-panel pl-statement"><h2><StudioIcon name="receipt" />{t('statement')}</h2>
                <h3>{t('income')}</h3>
                {line(t('packageRevenue'), s.package_revenue, 'item', 'layers')}
                {line(t('topupRevenue'), s.topup_revenue, 'item', 'bolt')}
                {line(t('refunds'), s.refunds, 'minus', 'undo')}
                {line(t('totalRevenue'), s.revenue, 'total')}
                <h3>{t('costs')}</h3>
                {line(t('aiPaid'), s.ai_paid, 'cost', 'sparkles')}
                {line(t('aiFree'), s.ai_free, 'cost', 'sparkles')}
                {s.ai_check > 0 && line(t('aiCheck'), s.ai_check, 'cost', 'key')}
                {line(t('storage'), s.storage, 'cost', 'database')}
                {report.expense_by_category.map((row) => <div key={row.category}>{line(t('cat_' + row.category), row.mmk, 'cost', categoryIcon[row.category])}</div>)}
                {line(t('totalCosts'), s.variable + s.fixed, 'total')}
                <div className={'pl-result ' + (profit ? 'is-profit' : 'is-loss')}><span><StudioIcon name={profit ? 'chart' : 'alert'} />{t(profit ? 'net' : 'loss')}</span><b>{mmk(s.net)}</b><small>{s.margin === null ? t('noRevenue') : t('margin', { value: percent(s.margin) })}</small></div>
                <p className="pl-footnote"><StudioIcon name="info" />{t('storageNote')}</p>
            </section>

            <section className="rv-panel ac-panel pl-chart-panel"><h2><StudioIcon name="bar-chart" />{t('monthly')}<span className="pl-legend"><i className="is-revenue" />{t('revenue')}<i className="is-costs" />{t('costsShort')}</span></h2>
                <div className="pl-chart" onMouseLeave={() => setHover(null)}>
                    <div className="pl-axis" aria-hidden="true">{[...ticks].reverse().map((value) => <span key={value}>{short(value)}</span>)}</div>
                    <div className="pl-plot">
                        <div className="pl-grid-lines" aria-hidden="true"><i /><i /><i /></div>
                        {report.months.map((m, index) => {
                            const cost = m.variable + m.fixed;
                            return <div key={m.month} className={'pl-col' + (hover === index ? ' is-hover' : '')} onMouseEnter={() => setHover(index)} onFocus={() => setHover(index)} onBlur={() => setHover(null)} tabIndex={0} aria-label={monthLabel(m.month, true) + ': ' + t('revenue') + ' ' + mmk(m.revenue) + ', ' + t('costsShort') + ' ' + mmk(cost) + ', ' + t('netShort') + ' ' + mmk(m.net)}>
                                <div className="pl-bars"><b className="is-revenue" style={{ height: (m.revenue / maxBar) * 100 + '%' }} /><b className="is-costs" style={{ height: (cost / maxBar) * 100 + '%' }} /></div>
                                <small>{monthLabel(m.month)}</small>
                                <em className={m.net >= 0 ? 'is-profit' : 'is-loss'}>{m.net >= 0 ? '+' : '−'}{short(Math.abs(m.net))}</em>
                                {hover === index && <div className="pl-tip" role="tooltip"><strong>{monthLabel(m.month, true)}</strong><span><i className="is-revenue" />{t('revenue')}<b>{mmk(m.revenue)}</b></span><span><i className="is-costs" />{t('costsShort')}<b>{mmk(cost)}</b></span><span className="pl-tip-net">{t('netShort')}<b>{mmk(m.net)}</b></span></div>}
                            </div>;
                        })}
                    </div>
                </div>
            </section>
        </div>

        <section className="rv-panel ac-panel pl-table-panel"><h2><StudioIcon name="calendar" />{t('monthly')}</h2>
            <div className="pl-table" role="table">
                <div className="pl-tr pl-th" role="row"><span>{t('month')}</span><span>{t('revenue')}</span><span>AI</span><span>{t('storage')}</span><span>{t('fixed')}</span><span>{t('netShort')}</span><span>%</span></div>
                {[...report.months].reverse().map((m) => <div className="pl-tr" role="row" key={m.month}><span data-label={t('month')}><strong>{monthLabel(m.month, true)}</strong></span><span data-label={t('revenue')}>{mmk(m.revenue)}</span><span data-label="AI">{mmk(m.ai_paid + m.ai_free + m.ai_check)}</span><span data-label={t('storage')}>{mmk(m.storage)}</span><span data-label={t('fixed')}>{mmk(m.fixed)}</span><span data-label={t('netShort')} className={m.net === 0 ? 'is-zero' : m.net > 0 ? 'is-profit' : 'is-loss'}><b>{mmk(m.net)}</b></span><span data-label="%">{percent(m.margin)}</span></div>)}
            </div>
        </section>

        <div className="pl-grid is-three">
            <section className="rv-panel ac-panel"><h2><StudioIcon name="users" />{t('customersTitle')}</h2>
                <div className="pl-split"><article><small>{t('paidCustomers')}</small><strong>{report.customers.paid}</strong></article><article><small>{t('freeCustomers')}</small><strong>{report.customers.free}</strong></article></div>
                <dl className="pl-facts"><div><dt>{t('perPaid')}</dt><dd>{report.customers.revenue_per_paid === null ? '—' : mmk(report.customers.revenue_per_paid)}</dd></div><div><dt>{t('aiPerPaid')}</dt><dd>{report.customers.ai_per_paid === null ? '—' : mmk(report.customers.ai_per_paid)}</dd></div><div><dt>{t('aiPerFree')}</dt><dd>{report.customers.ai_per_free === null ? '—' : mmk(report.customers.ai_per_free)}</dd></div></dl>
                <p className="pl-footnote"><StudioIcon name="info" />{t('freeNote')}</p>
            </section>
            <section className="rv-panel ac-panel"><h2><StudioIcon name="layers" />{t('packagesTitle')}</h2>
                {report.packages.length ? <ul className="pl-rank">{report.packages.map((p) => <li key={p.name}><span><strong>{p.name}</strong><small>{t('payments', { count: p.payments })}</small></span><b>{mmk(p.revenue_mmk)}</b><i style={{ width: (p.revenue_mmk / Math.max(1, report.packages[0].revenue_mmk)) * 100 + '%' }} /></li>)}</ul> : <p className="pl-empty">{t('noPackages')}</p>}
            </section>
            <section className="rv-panel ac-panel"><h2><StudioIcon name="receipt" />{t('byCategory')}<button type="button" className="pl-link" onClick={() => setDialog('expenses')}>{t('edit')}<StudioIcon name="arrow" /></button></h2>
                {report.expense_by_category.length ? <ul className="pl-rank">{report.expense_by_category.map((row) => <li key={row.category}><span><strong><StudioIcon name={categoryIcon[row.category]} />{t('cat_' + row.category)}</strong></span><b>{mmk(row.mmk)}</b><i className="is-cost" style={{ width: (row.mmk / Math.max(1, ...report.expense_by_category.map((r) => r.mmk))) * 100 + '%' }} /></li>)}</ul> : <p className="pl-empty">{t('noExpenses')}<button type="button" className="media-button" onClick={() => setDialog('expenses')}><StudioIcon name="plus" />{t('addExpense')}</button></p>}
            </section>
        </div>

        <section className="rv-panel ac-panel pl-partners"><h2><StudioIcon name="users" />{t('sharesTitle')}<span className="pl-actions">{hasPartners && <button type="button" className="media-button primary" onClick={() => setDialog('payout')}><StudioIcon name="wallet" />{t('recordPayout')}</button>}<button type="button" className="media-button" onClick={() => setDialog('partners')}><StudioIcon name="settings" />{t('partnersBtn')}</button></span></h2>
            {!hasPartners ? <p className="pl-empty">{t('noPartners')}<button type="button" className="media-button primary" onClick={() => setDialog('partners')}><StudioIcon name="users" />{t('setupPartners')}</button></p> : <div className="pl-share-grid">
                <article className="pl-share-card"><h3>{t('sharesRange')}</h3>
                    {report.shares.net <= 0 ? <p className="pl-footnote is-warn"><StudioIcon name="alert" />{t('lossNoShare')}</p> : <>
                        <dl className="pl-facts"><div><dt>{t('net')}</dt><dd>{mmk(report.shares.net)}</dd></div><div><dt>{t('reserve', { value: report.share_settings.reserve_percent + '%' })}</dt><dd>− {mmk(report.shares.reserve)}</dd></div><div className="is-total"><dt>{t('distributable')}</dt><dd>{mmk(report.shares.distributable)}</dd></div></dl>
                        <ul className="pl-people">{report.shares.partners.map((p) => <li key={p.id}><span className="pl-avatar">{p.name.slice(0, 1).toUpperCase()}</span><span><strong>{p.name}</strong><small>{p.percent}%</small></span><b>{mmk(p.mmk)}</b></li>)}</ul></>}
                </article>
                <article className="pl-share-card"><h3>{t('sharesAll', { month: monthLabel(report.partners.since, true) })}</h3>
                    <div className="pl-ledger" role="table"><div className="pl-ledger-row pl-th" role="row"><span>{t('partner')}</span><span>{t('earned')}</span><span>{t('paidOut')}</span><span>{t('available')}</span></div>
                        {report.partners.items.map((p) => <div className="pl-ledger-row" role="row" key={p.id}><span data-label={t('partner')}><span className="pl-avatar">{p.name.slice(0, 1).toUpperCase()}</span><strong>{p.name}</strong><small>{p.percent}%</small></span><span data-label={t('earned')}>{mmk(p.mmk)}</span><span data-label={t('paidOut')}>{mmk(p.paid)}</span><span data-label={t('available')} className={p.available < 0 ? 'is-loss' : 'is-profit'} title={p.available < 0 ? t('overdrawn') : undefined}><b>{mmk(p.available)}</b></span></div>)}
                    </div>
                    {report.partners.net <= 0 && <p className="pl-footnote is-warn"><StudioIcon name="alert" />{t('lossNoShare')}</p>}
                </article>
                <article className="pl-share-card pl-payouts"><h3>{t('payoutsTitle')}</h3>
                    {report.payouts.length ? <ul>{report.payouts.map((p) => <li key={p.id}><span><strong>{p.partner_name}</strong><small>{p.paid_on}{p.note ? ' · ' + p.note : ''}</small></span><b>{mmk(p.amount_mmk)}</b><button type="button" className="pl-icon-button" aria-label={t('delete')} onClick={() => setConfirm({ text: t('deletePayout'), run: () => act(() => mediaApi(endpoints.payout.replace('ID', String(p.id)), 'DELETE'), t('deleted')) })}><StudioIcon name="trash" /></button></li>)}</ul> : <p className="pl-empty">{t('noPayouts')}</p>}
                </article>
            </div>}
        </section>

        {dialog === 'expenses' && <ExpensesDialog report={report} endpoints={endpoints} mmk={mmk} monthLabel={monthLabel} onClose={() => setDialog(null)} onChanged={() => void load()} onConfirm={setConfirm} />}
        {dialog === 'partners' && <PartnersDialog settings={report.share_settings} endpoint={endpoints.shares} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); void load(); }} />}
        {dialog === 'payout' && <PayoutDialog partners={report.partners.items} endpoint={endpoints.payouts} mmk={mmk} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); void load(); }} />}
        <MediaDialog open={!!confirm} title={t('delete')} headerIcon="trash" className="accounts-dialog pl-confirm" animated onClose={() => setConfirm(null)}>
            <div className="accounts-dialog-body"><p className="pl-confirm-text">{confirm?.text}</p></div>
            <footer className="accounts-dialog-footer"><button type="button" className="media-button" onClick={() => setConfirm(null)}>{t('cancel')}</button><button type="button" className="media-button primary pl-danger" onClick={() => { const job = confirm; setConfirm(null); void job?.run().catch(() => toast.error(t('error'))); }}><StudioIcon name="trash" />{t('delete')}</button></footer>
        </MediaDialog>
    </section></AppLayout>;
}

function fieldError(errors: Record<string, string[]>, key: string) { return errors[key]?.[0] ? <small className="accounts-field-error" role="alert">{errors[key][0]}</small> : null; }

function ExpensesDialog({ report, endpoints, mmk, monthLabel, onClose, onChanged, onConfirm }: { report: Report; endpoints: Endpoints; mmk: (v: number) => string; monthLabel: (k: string, long?: boolean) => string; onClose: () => void; onChanged: () => void; onConfirm: (c: { text: string; run: () => Promise<void> } | null) => void }) {
    const { t } = useProfitText();
    const toast = useToast();
    const blank = { name: '', category: 'server', amount: '', currency: 'MMK', recurrence: 'monthly' as 'monthly' | 'once', start: report.range.current, end: '', date: new Date().toISOString().slice(0, 10), note: '' };
    const [form, setForm] = useState(blank);
    const [editing, setEditing] = useState<number | null>(null);
    const [open, setOpen] = useState(report.expenses.length === 0);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [saving, setSaving] = useState(false);
    function edit(e: Expense) { setEditing(e.id); setOpen(true); setErrors({}); setForm({ name: e.name, category: e.category, amount: String(e.amount), currency: e.currency, recurrence: e.recurrence, start: e.starts_on.slice(0, 7), end: e.ends_on ? e.ends_on.slice(0, 7) : '', date: e.starts_on, note: e.note ?? '' }); }
    function reset() { setEditing(null); setForm(blank); setErrors({}); setOpen(false); }
    async function submit(event: FormEvent) {
        event.preventDefault(); setSaving(true); setErrors({});
        const monthly = form.recurrence === 'monthly';
        const body = { name: form.name, category: form.category, amount: form.amount, currency: form.currency, recurrence: form.recurrence, note: form.note || null,
            starts_on: monthly ? form.start + '-01' : form.date, ends_on: monthly && form.end ? form.end + '-01' : null };
        try {
            await mediaApi(editing ? endpoints.expense.replace('ID', String(editing)) : endpoints.expenses, editing ? 'PUT' : 'POST', body);
            toast.success(t('saved')); reset(); onChanged();
        } catch (error) { if (error instanceof MediaApiError && error.status === 422) setErrors(error.fields); else toast.error(t('error')); }
        finally { setSaving(false); }
    }
    const set = (key: keyof typeof blank, value: string) => setForm((current) => ({ ...current, [key]: value }));
    return <MediaDialog open title={t('expensesTitle')} headerIcon="receipt" headerDetail={t('expensesHint')} className="accounts-dialog pl-dialog pl-expenses" animated onClose={onClose}>
        <div className="accounts-dialog-body">
            {report.expenses.length > 0 && <ul className="pl-expense-list">{report.expenses.map((e) => <li key={e.id} className={editing === e.id ? 'is-editing' : ''}>
                <span className="pl-cat-icon"><StudioIcon name={categoryIcon[e.category] ?? 'layers'} /></span>
                <span className="pl-expense-main"><strong>{e.name}</strong><small>{t('cat_' + e.category)} · {e.recurrence === 'monthly' ? monthLabel(e.starts_on.slice(0, 7), true) + ' → ' + (e.ends_on ? monthLabel(e.ends_on.slice(0, 7), true) : '…') : e.starts_on}</small></span>
                <span className={'pl-chip ' + (e.recurrence === 'monthly' ? (e.active ? 'is-on' : 'is-off') : '')}>{e.recurrence === 'monthly' ? t(e.active ? 'running' : 'ended') : t('once')}</span>
                <span className="pl-expense-amount"><b>{new Intl.NumberFormat().format(e.amount)} {e.currency}{e.recurrence === 'monthly' ? ' ' + t('perMonth') : ''}</b>{e.currency !== 'MMK' && <small>{t('approx', { value: mmk(e.amount_mmk) })}</small>}</span>
                <span className="pl-row-actions"><button type="button" className="pl-icon-button" aria-label={t('edit')} onClick={() => edit(e)}><StudioIcon name="edit" /></button><button type="button" className="pl-icon-button" aria-label={t('delete')} onClick={() => onConfirm({ text: t('deleteConfirm', { name: e.name }), run: async () => { await mediaApi(endpoints.expense.replace('ID', String(e.id)), 'DELETE'); toast.success(t('deleted')); if (editing === e.id) reset(); onChanged(); } })}><StudioIcon name="trash" /></button></span>
            </li>)}</ul>}
            {!open ? <button type="button" className="pl-add" onClick={() => { reset(); setOpen(true); }}><StudioIcon name="plus" />{t('addExpense')}</button> :
                <form className="pl-form" onSubmit={submit}>
                    <h3><StudioIcon name={editing ? 'edit' : 'plus'} />{t(editing ? 'editExpense' : 'addExpense')}</h3>
                    <div className="pl-form-grid">
                        <label className="is-wide"><span>{t('name')} *</span><input required maxLength={120} placeholder={t('namePlaceholder')} value={form.name} onChange={(e) => set('name', e.target.value)} />{fieldError(errors, 'name')}</label>
                        <div className="pl-field"><span>{t('category')}</span><SelectField label={t('category')} value={form.category} options={report.categories.map((c) => ({ value: c, label: t('cat_' + c) }))} onChange={(v) => set('category', v)} /></div>
                        <div className="pl-field"><span>{t('recurrence')}</span><div className="pl-toggle" role="group">{(['monthly', 'once'] as const).map((r) => <button type="button" key={r} aria-pressed={form.recurrence === r} className={form.recurrence === r ? 'is-active' : ''} onClick={() => set('recurrence', r)}>{t(r === 'monthly' ? 'monthlyCost' : 'once')}</button>)}</div></div>
                        <label><span>{t('amount')} *</span><input required type="number" inputMode="decimal" min="0.01" step="0.01" value={form.amount} onChange={(e) => set('amount', e.target.value)} />{fieldError(errors, 'amount')}</label>
                        <div className="pl-field"><span>{t('currency')}</span><SelectField label={t('currency')} value={form.currency} options={report.currencies.map((c) => ({ value: c, label: c }))} onChange={(v) => set('currency', v)} /></div>
                        {form.recurrence === 'monthly' ? <>
                            <label><span>{t('startMonth')} *</span><input required type="month" value={form.start} onChange={(e) => set('start', e.target.value)} />{fieldError(errors, 'starts_on')}</label>
                            <label><span>{t('endMonth')}</span><input type="month" min={form.start} value={form.end} onChange={(e) => set('end', e.target.value)} /><small>{t('ongoing')}</small>{fieldError(errors, 'ends_on')}</label>
                        </> : <label><span>{t('date')} *</span><input required type="date" value={form.date} onChange={(e) => set('date', e.target.value)} />{fieldError(errors, 'starts_on')}</label>}
                        <label className="is-wide"><span>{t('note')}</span><input maxLength={500} value={form.note} onChange={(e) => set('note', e.target.value)} /></label>
                    </div>
                    <div className="pl-form-actions"><button type="button" className="media-button" onClick={reset}>{t('cancel')}</button><button type="submit" className="media-button primary" disabled={saving}><StudioIcon name={saving ? 'loader' : 'save'} className={saving ? 'accounts-refresh-spin' : ''} />{t('save')}</button></div>
                </form>}
            {report.expenses.length === 0 && !open && <p className="pl-empty">{t('noExpenses')}</p>}
        </div>
        <footer className="accounts-dialog-footer"><button type="button" className="media-button" onClick={onClose}>{t('close')}</button></footer>
    </MediaDialog>;
}

function PartnersDialog({ settings, endpoint, onClose, onSaved }: { settings: Report['share_settings']; endpoint: string; onClose: () => void; onSaved: () => void }) {
    const { t } = useProfitText();
    const toast = useToast();
    const [reserve, setReserve] = useState(String(settings.reserve_percent));
    const [rows, setRows] = useState<{ id: string | null; name: string; percent: string }[]>(settings.partners.length ? settings.partners.map((p) => ({ id: p.id, name: p.name, percent: String(p.percent) })) : [{ id: null, name: '', percent: '50' }, { id: null, name: '', percent: '50' }]);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [saving, setSaving] = useState(false);
    const total = useMemo(() => rows.reduce((sum, r) => sum + (Number(r.percent) || 0), 0), [rows]);
    const ok = Math.abs(total - 100) < 0.001;
    async function submit(event: FormEvent) {
        event.preventDefault(); setSaving(true); setErrors({});
        try { await mediaApi(endpoint, 'PUT', { revision: settings.revision, reserve_percent: reserve || '0', partners: rows.map((r) => ({ id: r.id, name: r.name, percent: r.percent || '0' })) }); toast.success(t('saved')); onSaved(); }
        catch (error) { if (error instanceof MediaApiError && error.status === 422) setErrors(error.fields); else toast.error(t('error')); }
        finally { setSaving(false); }
    }
    const update = (index: number, patch: Partial<(typeof rows)[number]>) => setRows((current) => current.map((r, i) => (i === index ? { ...r, ...patch } : r)));
    const firstError = Object.values(errors).flat()[0];
    return <MediaDialog open title={t('partnersTitle')} headerIcon="users" headerDetail={t('partnersHint')} className="accounts-dialog pl-dialog" animated onClose={onClose}>
        <form onSubmit={submit}><div className="accounts-dialog-body pl-form">
            <label className="pl-reserve"><span>{t('reservePercent')}</span><div className="pl-suffix"><input type="number" min="0" max="100" step="0.01" value={reserve} onChange={(e) => setReserve(e.target.value)} /><em>%</em></div></label>
            <div className="pl-partner-rows">{rows.map((row, index) => <div className="pl-partner-row" key={index}>
                <span className="pl-avatar">{(row.name || '?').slice(0, 1).toUpperCase()}</span>
                <input required maxLength={120} placeholder={t('partnerPlaceholder')} aria-label={t('partner')} value={row.name} onChange={(e) => update(index, { name: e.target.value })} />
                <div className="pl-suffix"><input required type="number" min="0" max="100" step="0.01" aria-label={t('percent')} value={row.percent} onChange={(e) => update(index, { percent: e.target.value })} /><em>%</em></div>
                <button type="button" className="pl-icon-button" aria-label={t('remove')} disabled={rows.length <= 1} onClick={() => setRows((current) => current.filter((_, i) => i !== index))}><StudioIcon name="trash" /></button>
            </div>)}</div>
            <div className="pl-partner-foot"><button type="button" className="pl-add" disabled={rows.length >= 10} onClick={() => setRows((current) => [...current, { id: null, name: '', percent: '0' }])}><StudioIcon name="plus" />{t('addPartner')}</button><span className={'pl-total ' + (ok ? 'is-ok' : 'is-bad')}><StudioIcon name={ok ? 'check' : 'alert'} />{t('totalShare', { value: Math.round(total * 100) / 100 + '%' })}{!ok && ' · ' + t('mustBe100')}</span></div>
            {firstError && <small className="accounts-field-error" role="alert">{firstError}</small>}
        </div>
        <footer className="accounts-dialog-footer"><button type="button" className="media-button" onClick={onClose}>{t('cancel')}</button><button type="submit" className="media-button primary" disabled={saving || !ok}><StudioIcon name={saving ? 'loader' : 'save'} className={saving ? 'accounts-refresh-spin' : ''} />{t('save')}</button></footer></form>
    </MediaDialog>;
}

function PayoutDialog({ partners, endpoint, mmk, onClose, onSaved }: { partners: Report['partners']['items']; endpoint: string; mmk: (v: number) => string; onClose: () => void; onSaved: () => void }) {
    const { t } = useProfitText();
    const toast = useToast();
    const today = new Date().toISOString().slice(0, 10);
    const [form, setForm] = useState({ partner_id: partners[0]?.id ?? '', amount: '', paid_on: today, note: '' });
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [saving, setSaving] = useState(false);
    const selected = partners.find((p) => p.id === form.partner_id);
    async function submit(event: FormEvent) {
        event.preventDefault(); setSaving(true); setErrors({});
        try { await mediaApi(endpoint, 'POST', { ...form, note: form.note || null }); toast.success(t('saved')); onSaved(); }
        catch (error) { if (error instanceof MediaApiError && error.status === 422) setErrors(error.fields); else toast.error(t('error')); }
        finally { setSaving(false); }
    }
    return <MediaDialog open title={t('payoutTitle')} headerIcon="wallet" headerDetail={t('payoutHint')} className="accounts-dialog pl-dialog pl-payout-dialog" animated onClose={onClose}>
        <form onSubmit={submit}><div className="accounts-dialog-body pl-form"><div className="pl-form-grid">
            <div className="pl-field is-wide"><span>{t('partner')}</span><SelectField label={t('partner')} value={form.partner_id} options={partners.map((p) => ({ value: p.id, label: p.name, detail: t('available') + ' ' + mmk(p.available) }))} onChange={(v) => setForm((c) => ({ ...c, partner_id: v }))} />{fieldError(errors, 'partner_id')}</div>
            <label><span>{t('amountMmk')} *</span><input required type="number" inputMode="decimal" min="0.01" step="0.01" value={form.amount} onChange={(e) => setForm((c) => ({ ...c, amount: e.target.value }))} />{selected && <small>{t('available')}: {mmk(selected.available)}</small>}{fieldError(errors, 'amount')}</label>
            <label><span>{t('paidOn')} *</span><input required type="date" max={today} value={form.paid_on} onChange={(e) => setForm((c) => ({ ...c, paid_on: e.target.value }))} />{fieldError(errors, 'paid_on')}</label>
            <label className="is-wide"><span>{t('note')}</span><input maxLength={500} value={form.note} onChange={(e) => setForm((c) => ({ ...c, note: e.target.value }))} /></label>
        </div></div>
        <footer className="accounts-dialog-footer"><button type="button" className="media-button" onClick={onClose}>{t('cancel')}</button><button type="submit" className="media-button primary" disabled={saving}><StudioIcon name={saving ? 'loader' : 'save'} className={saving ? 'accounts-refresh-spin' : ''} />{t('save')}</button></footer></form>
    </MediaDialog>;
}
