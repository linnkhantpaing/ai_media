import { useEffect, useRef, useState } from 'react';
import { BrandStage, MarkControls, OutroControls } from '@/components/brand-studio';
import { StudioIcon } from '@/components/studio-icon';
import { useBrandText } from '@/lib/brand-i18n';
import { mediaApi, MediaApiError } from '@/lib/media-api';
import { useToast } from '@/lib/toast';
import type { BrandKit, BrandKitDefaults } from '@/types/media';
import '../../css/brand.css';

const ENDPOINT = '/settings/brand';

/** Preferences → Brand Kit: logo, channel name, outro line and how the mark starts on new projects. */
export function BrandKitTab({ allowed, billingUrl }: { allowed: boolean; billingUrl?: string }) {
    const b = useBrandText(), toast = useToast();
    const [kit, setKit] = useState<BrandKit | null>(null);
    const [handle, setHandle] = useState(''), [outro, setOutro] = useState(''), [like, setLike] = useState(''), [follow, setFollow] = useState(''), [defaults, setDefaults] = useState<BrandKitDefaults | null>(null);
    const [busy, setBusy] = useState<'' | 'logo' | 'save'>(''), [errors, setErrors] = useState<Record<string, string[]>>({});
    const input = useRef<HTMLInputElement>(null);
    function load(next: BrandKit) { setKit(next); setHandle(next.handle); setOutro(next.outro_text); setLike(next.like_label); setFollow(next.follow_label); setDefaults(next.defaults); }
    useEffect(() => { void mediaApi<{ brand: BrandKit }>(ENDPOINT).then(data => load(data.brand)).catch(() => toast.error(b('failed'))); }, []);
    function fail(e: unknown) { const fields = e instanceof MediaApiError ? e.fields : {}; setErrors(fields); toast.error(Object.values(fields).flat().join(' ') || b('failed')); }
    async function upload(file: File) {
        setBusy('logo'); setErrors({});
        const form = new FormData(); form.append('logo', file);
        try { const data = await mediaApi<{ brand: BrandKit }>(ENDPOINT + '/logo', 'POST', form); setKit(data.brand); toast.success(b('logoSaved')); } catch (e) { fail(e); } finally { setBusy(''); }
    }
    async function removeLogo() {
        setBusy('logo');
        try { const data = await mediaApi<{ brand: BrandKit }>(ENDPOINT + '/logo', 'DELETE'); setKit(data.brand); toast.success(b('logoRemoved')); } catch (e) { fail(e); } finally { setBusy(''); }
    }
    async function save() {
        if (!defaults) return;
        setBusy('save'); setErrors({});
        try { const data = await mediaApi<{ brand: BrandKit }>(ENDPOINT, 'PUT', { handle, outro_text: outro, like_label: like, follow_label: follow, defaults }); load(data.brand); toast.success(b('saved')); } catch (e) { fail(e); } finally { setBusy(''); }
    }
    if (!kit || !defaults) return <p className="bk-writing"><StudioIcon name="loader" className="is-spinning" /></p>;
    const draft: BrandKit = { ...kit, handle, outro_text: outro, like_label: like, follow_label: follow };
    const dirty = handle !== kit.handle || outro !== kit.outro_text || like !== kit.like_label || follow !== kit.follow_label || JSON.stringify(defaults) !== JSON.stringify(kit.defaults);
    return <div className="bk-kit">
        <header className="bk-card-head"><StudioIcon name="image" /><div><strong>{b('kitTitle')}</strong><small>{b('kitHint')}</small></div></header>
        {!allowed && <p className="bk-locked"><StudioIcon name="crown" /><span>{b('kitPaidNote')}</span>{billingUrl && <a className="bk-pill is-gold" href={billingUrl}>{b('viewPlans')}</a>}</p>}
        <div className="bk-kit-grid">
            <section className="bk-card">
                <div className="bk-field"><span>{b('logo')}</span>
                    <div className="bk-logo-box">{kit.logo ? <img src={kit.logo.url} alt={b('logo')} /> : <StudioIcon name="image" />}</div>
                    <small className="bk-hint">{b('logoHint')}</small>
                    <div className="bk-row"><input ref={input} type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={e => { const file = e.target.files?.[0]; e.target.value = ''; if (file) void upload(file); }} />
                        <button type="button" className="bk-pill is-primary" disabled={!!busy} onClick={() => input.current?.click()}><StudioIcon name={busy === 'logo' ? 'loader' : 'upload'} className={busy === 'logo' ? 'is-spinning' : ''} />{busy === 'logo' ? b('uploading') : b(kit.logo ? 'replaceLogo' : 'uploadLogo')}</button>
                        {kit.logo && <button type="button" className="bk-pill" disabled={!!busy} onClick={() => void removeLogo()}><StudioIcon name="trash" />{b('removeLogo')}</button>}</div>
                    {errors.logo && <small role="alert" className="bk-failed">{errors.logo.join(' ')}</small>}
                </div>
                <label className="bk-field"><span>{b('handle')}</span><input value={handle} maxLength={40} placeholder="@MyRecap" onChange={e => setHandle(e.target.value)} /><small className="bk-hint">{b('handleHint')}</small>{errors.handle && <small role="alert" className="bk-failed">{errors.handle.join(' ')}</small>}</label>
                <label className="bk-field"><span>{b('outroLine')}</span><input value={outro} maxLength={80} placeholder={kit.placeholders.outro_text} onChange={e => setOutro(e.target.value)} /><small className="bk-hint">{b('outroLineHint')}</small></label>
                <div className="bk-label-pair"><label className="bk-field"><span>{b('likeLabel')}</span><input value={like} maxLength={24} placeholder={kit.placeholders.like_label} onChange={e => setLike(e.target.value)} /></label><label className="bk-field"><span>{b('followLabel')}</span><input value={follow} maxLength={24} placeholder={kit.placeholders.follow_label} onChange={e => setFollow(e.target.value)} /></label></div>
                <small className="bk-hint">{b('labelHint')}</small>
            </section>
            <section className="bk-card">
                <div className="bk-field"><span>{b('preview')}</span><BrandStage mark={defaults} kit={draft} /></div>
                <div className="bk-field"><span>{b('defaultsTitle')}</span></div>
                <MarkControls value={defaults} kit={draft} onChange={patch => setDefaults(current => current ? { ...current, ...patch } : current)} />
                <OutroControls style={defaults.outro_style} color={defaults.outro_color} kit={draft} onChange={next => setDefaults(current => current ? { ...current, ...(next.style ? { outro_style: next.style } : {}), ...(next.color ? { outro_color: next.color } : {}) } : current)} />
            </section>
        </div>
        <div className="bk-row is-end"><button type="button" className="bk-pill is-primary" disabled={!dirty || !!busy} onClick={() => void save()}><StudioIcon name={busy === 'save' ? 'loader' : 'check'} className={busy === 'save' ? 'is-spinning' : ''} />{b('save')}</button></div>
    </div>;
}
