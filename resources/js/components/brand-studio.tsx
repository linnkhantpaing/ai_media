import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { SelectField } from '@/components/media-workflow';
import { StudioIcon } from '@/components/studio-icon';
import { useBrandText, type BrandWord } from '@/lib/brand-i18n';
import { failureCode, formatTime, mediaApi } from '@/lib/media-api';
import { useMediaText } from '@/lib/media-i18n';
import { useToast } from '@/lib/toast';
import type { BrandKit, MediaSettings, MusicTrack, OutroStyle, PostKit } from '@/types/media';
import '../../css/brand.css';

type Change = <K extends keyof MediaSettings>(key: K, value: MediaSettings[K]) => void;
type Mark = { mark: 'off' | 'corner' | 'center' | 'moving'; corner: 'tl' | 'tr' | 'bl' | 'br'; size: 's' | 'm' | 'l'; opacity: number };

const CORNER_BOX = { s: 0.07, m: 0.1, l: 0.14 } as const;
const CENTER_BOX = { s: 0.22, m: 0.32, l: 0.42 } as const;
const TEXT_CORNER = { s: 0.035, m: 0.045, l: 0.06 } as const;
const TEXT_CENTER = { s: 0.09, m: 0.12, l: 0.16 } as const;
const HOPS = ['tr', 'bl', 'tl', 'br'] as const;

export function markOf(settings: Partial<MediaSettings>): Mark {
    return { mark: settings.brand_mark ?? 'off', corner: settings.brand_corner ?? 'tr', size: settings.brand_size ?? 'm', opacity: settings.brand_opacity ?? 0.8 };
}

/**
 * The customer's mark drawn over a preview frame with the same sizes and positions the export
 * uses (BrandPlan on the server), so what they see is what they get. Units are % of the frame.
 */
export function BrandMarkLayer({ mark, kit, width, height, top = 0, bottom = 0 }: { mark: Mark; kit?: BrandKit | null; width: number; height: number; top?: number; bottom?: number }) {
    if (mark.mark === 'off' || !kit || (!kit.logo && !kit.handle.trim())) return null;
    const short = Math.min(width, height), margin = Math.max(12, Math.round(short * 0.035));
    const pct = (value: number, of: number) => (value / of) * 100 + '%';
    const corner = (c: string, w: number, h: number) => ({ x: c.endsWith('l') ? margin : width - w - margin, y: c.startsWith('t') ? margin + top : height - h - margin - bottom });
    if (kit.logo) {
        const fit = (box: number, maxWidth: number) => { const scale = Math.min(box / Math.max(1, kit.logo!.height), maxWidth / Math.max(1, kit.logo!.width)); return [kit.logo!.width * scale, kit.logo!.height * scale]; };
        const [w, h] = mark.mark === 'center' ? fit(short * CENTER_BOX[mark.size], width * 0.8) : fit(short * CORNER_BOX[mark.size], short * CORNER_BOX[mark.size] * 2.6);
        const style: CSSProperties & Record<string, string | number> = { width: pct(w, width), opacity: mark.opacity };
        if (mark.mark === 'center') Object.assign(style, { left: pct((width - w) / 2, width), top: pct((height - h) / 2, height) });
        else if (mark.mark === 'corner') { const p = corner(mark.corner, w, h); Object.assign(style, { left: pct(p.x, width), top: pct(p.y, height) }); }
        else { const start = HOPS.indexOf(mark.corner); HOPS.forEach((_, i) => { const p = corner(HOPS[(start + i) % 4], w, h); style['--x' + i] = pct(p.x, width); style['--y' + i] = pct(p.y, height); }); }
        return <div className="bk-mark-layer" aria-hidden="true"><img className={'bk-mark-logo' + (mark.mark === 'moving' ? ' is-moving' : '')} src={kit.logo.url} alt="" style={style} /></div>;
    }
    const size = short * (mark.mark === 'center' ? TEXT_CENTER : TEXT_CORNER)[mark.size];
    const place = (c: string) => ({ left: pct(c.endsWith('l') ? margin : width - margin, width), top: pct(c.startsWith('t') ? margin + top : height - margin - bottom, height), tx: c.endsWith('l') ? '0' : '-100%', ty: c.startsWith('t') ? '0' : '-100%' });
    const style: CSSProperties & Record<string, string | number> = { fontSize: (size / width) * 100 + 'cqw', opacity: mark.opacity };
    if (mark.mark === 'center') Object.assign(style, { left: '50%', top: '50%', transform: 'translate(-50%,-50%)' });
    else if (mark.mark === 'corner') { const p = place(mark.corner); Object.assign(style, { left: p.left, top: p.top, transform: `translate(${p.tx},${p.ty})` }); }
    else { const start = HOPS.indexOf(mark.corner); HOPS.forEach((_, i) => { const p = place(HOPS[(start + i) % 4]); Object.assign(style, { ['--x' + i]: p.left, ['--y' + i]: p.top, ['--t' + i]: `translate(${p.tx},${p.ty})` }); }); }
    return <div className="bk-mark-layer" aria-hidden="true"><span className={'bk-mark-text' + (mark.mark === 'moving' ? ' is-moving' : '')} style={style}>{kit.handle}</span></div>;
}

/** A small sample frame showing where the mark sits (Brand Kit page and Shorts options). */
export function BrandStage({ mark, kit, vertical = false }: { mark: Mark; kit?: BrandKit | null; vertical?: boolean }) {
    const [w, h] = vertical ? [1080, 1920] : [1920, 1080];
    return <div className={'bk-stage' + (vertical ? ' is-vertical' : '')}><div className="bk-stage-scene" /><BrandMarkLayer mark={mark} kit={kit} width={w} height={h} top={vertical ? Math.round(h * 0.06) : 0} bottom={vertical ? Math.round(h * 0.1) : 0} /></div>;
}

function Chips<T extends string>({ value, options, onChange, disabled, label }: { value: T; options: [T, string][]; onChange: (value: T) => void; disabled?: boolean; label: string }) {
    return <div className="bk-chips" role="group" aria-label={label}>{options.map(([key, text]) => <button key={key} type="button" aria-pressed={value === key} className={value === key ? 'is-selected' : ''} disabled={disabled} onClick={() => onChange(key)}>{text}</button>)}</div>;
}

function Locked({ text, billingUrl }: { text: string; billingUrl?: string }) {
    const b = useBrandText();
    return <p className="bk-locked"><StudioIcon name="crown" /><span>{text}</span>{billingUrl && <Link className="bk-pill is-gold" href={billingUrl}>{b('viewPlans')}</Link>}</p>;
}

/** Mark placement, size, visibility and the outro card. Used by the Studio Brand tab, Shorts options and the Brand Kit page. */
export function MarkControls({ value, onChange, disabled, kit }: { value: Mark & { outro: boolean }; onChange: (patch: Partial<Mark & { outro: boolean }>) => void; disabled?: boolean; kit?: BrandKit | null }) {
    const b = useBrandText();
    const on = value.mark !== 'off';
    return <div className="bk-controls">
        <div className="bk-field"><span>{b('placement')}</span><Chips label={b('placement')} value={value.mark} disabled={disabled} onChange={mark => onChange({ mark })} options={(['off', 'corner', 'center', 'moving'] as const).map(key => [key, b(('mark_' + key) as BrandWord)])} />{on && <small className="bk-hint">{b(('markHint_' + value.mark) as BrandWord)}</small>}</div>
        {(value.mark === 'corner' || value.mark === 'moving') && <div className="bk-field"><span>{b(value.mark === 'moving' ? 'startCorner' : 'corner')}</span><div className="bk-corners" role="group" aria-label={b('corner')}>{(['tl', 'tr', 'bl', 'br'] as const).map(key => <button key={key} type="button" aria-label={b(('corner_' + key) as BrandWord)} title={b(('corner_' + key) as BrandWord)} aria-pressed={value.corner === key} className={'is-' + key + (value.corner === key ? ' is-selected' : '')} disabled={disabled} onClick={() => onChange({ corner: key })}><i /></button>)}</div></div>}
        {on && <div className="bk-field"><span>{b('size')}</span><Chips label={b('size')} value={value.size} disabled={disabled} onChange={size => onChange({ size })} options={(['s', 'm', 'l'] as const).map(key => [key, b(('size_' + key) as BrandWord)])} /></div>}
        {on && <label className="bk-field bk-range"><span>{b('opacity')}<b>{Math.round(value.opacity * 100)}%</b></span><input type="range" min={0.1} max={1} step={0.05} value={value.opacity} disabled={disabled} onChange={e => onChange({ opacity: Number(e.target.value) })} /></label>}
        <label className={'bk-switch' + (value.outro ? ' is-on' : '')}><input type="checkbox" role="switch" checked={value.outro} disabled={disabled || (!kit?.logo && !kit?.handle.trim())} onChange={e => onChange({ outro: e.target.checked })} /><span><strong>{b('outro')}</strong><small>{b('outroHint')}</small></span></label>
    </div>;
}

const OUTRO_COLORS = ['#FFD400', '#FF3B5C', '#34E0A1', '#7C6CFF', '#FFFFFF'];

/**
 * Animated preview of the end card, built with the same timings as the export (OutroCard on the
 * server): logo in, name and line, Like / Follow buttons popping and Like being tapped. Loops.
 */
export function OutroPreview({ style, color, kit, vertical = false }: { style: OutroStyle; color: string; kit?: BrandKit | null; vertical?: boolean }) {
    const b = useBrandText();
    const [run, setRun] = useState(0);
    useEffect(() => { const timer = setInterval(() => setRun(value => value + 1), 4200); return () => clearInterval(timer); }, []);
    useEffect(() => { setRun(value => value + 1); }, [style, color]);
    const name = kit?.handle.trim() ?? '';
    const line = kit?.outro_text.trim() || kit?.placeholders?.outro_text || 'Follow for more';
    const like = kit?.like_label.trim() || kit?.placeholders?.like_label || 'Like';
    const follow = kit?.follow_label.trim() || kit?.placeholders?.follow_label || 'Follow';
    const letter = (name.replace(/^[@#]+/, '')[0] ?? 'Z').toUpperCase();
    return <div className={'bk-outro is-' + style + (vertical ? ' is-vertical' : '')} style={{ '--accent': color } as CSSProperties} aria-label={b('outroSection')}>
        <div className="bk-outro-stage" key={run}>
            <div className="bk-stage-scene bk-outro-bg" />
            <div className="bk-o-center">
                <div className="bk-o-mark">{style === 'pop' && <span className="bk-o-plate" />}{style === 'glow' && <span className="bk-o-glow" />}
                    {kit?.logo ? <img src={kit.logo.url} alt="" className="bk-o-logo" /> : <span className="bk-o-mono">{letter}</span>}</div>
                {style === 'slide' && <span className="bk-o-bar" />}
                {name && <strong className="bk-o-name">{name}</strong>}
                <span className="bk-o-line">{line}</span>
                {style !== 'minimal' && <div className="bk-o-buttons"><span className="bk-o-btn is-like"><i className="bk-o-heart" /><b>{like}</b><em className="bk-o-ripple" /></span><span className="bk-o-btn is-follow"><i className="bk-o-plus" /><b>{follow}</b></span></div>}
            </div>
        </div>
        <button type="button" className="bk-round bk-outro-replay" aria-label={b('replay')} title={b('replay')} onClick={() => setRun(value => value + 1)}><StudioIcon name="refresh" /></button>
    </div>;
}

/** End card style, accent colour and its animated preview. */
export function OutroControls({ style, color, onChange, kit, disabled, kitUrl, vertical = false }: { style: OutroStyle; color: string; onChange: (patch: { style?: OutroStyle; color?: string }) => void; kit?: BrandKit | null; disabled?: boolean; kitUrl?: string; vertical?: boolean }) {
    const b = useBrandText();
    return <div className="bk-outro-controls">
        <OutroPreview style={style} color={color} kit={kit} vertical={vertical} />
        <div className="bk-field"><span>{b('outroStyle')}</span><Chips label={b('outroStyle')} value={style} disabled={disabled} onChange={value => onChange({ style: value })} options={(['pop', 'glow', 'slide', 'minimal'] as const).map(key => [key, b(('outro_' + key) as BrandWord)])} /><small className="bk-hint">{b(('outroHint_' + style) as BrandWord)}</small></div>
        <div className="bk-field"><span>{b('accent')}</span><div className="bk-swatches">{OUTRO_COLORS.map(value => <button key={value} type="button" disabled={disabled} aria-label={value} aria-pressed={color.toUpperCase() === value} className={color.toUpperCase() === value ? 'is-selected' : ''} style={{ background: value }} onClick={() => onChange({ color: value })} />)}<label className="bk-swatch-custom" title={b('accent')}><input type="color" disabled={disabled} value={color} onChange={e => onChange({ color: e.target.value.toUpperCase() })} /><StudioIcon name="edit" /></label></div></div>
        {kitUrl && <small className="bk-muted"><StudioIcon name="edit" /><Link href={kitUrl}>{b('editTexts')}</Link></small>}
    </div>;
}

/** Studio "Brand" tab (and the Shorts brand row). */
export function BrandControls({ settings, change, disabled, kit, kitUrl, allowed, billingUrl, stage = false, vertical = false }: { settings: MediaSettings; change: Change; disabled: boolean; kit?: BrandKit | null; kitUrl?: string; allowed: boolean; billingUrl?: string; stage?: boolean; vertical?: boolean }) {
    const b = useBrandText();
    const hasBrand = !!kit && (!!kit.logo || !!kit.handle.trim());
    const mark = markOf(settings);
    const patch = (next: Partial<Mark & { outro: boolean }>) => {
        if (next.mark !== undefined) change('brand_mark', next.mark);
        if (next.corner !== undefined) change('brand_corner', next.corner);
        if (next.size !== undefined) change('brand_size', next.size);
        if (next.opacity !== undefined) change('brand_opacity', next.opacity);
        if (next.outro !== undefined) change('brand_outro', next.outro);
    };
    return <div className="bk-panel">
        <header className="bk-panel-head"><StudioIcon name="image" /><div><strong>{b('brandTitle')}</strong><small>{b('brandHint')}</small></div></header>
        {!allowed && <Locked text={b('paidOnly')} billingUrl={billingUrl} />}
        {allowed && !hasBrand && <p className="bk-notice"><StudioIcon name="info" /><span>{b('noBrand')}</span>{kitUrl && <Link className="bk-pill" href={kitUrl}>{b('openBrandKit')}</Link>}</p>}
        {allowed && hasBrand && !kit?.logo && <p className="bk-muted"><StudioIcon name="info" />{b('usingText')} {kitUrl && <Link href={kitUrl}>{b('openBrandKit')}</Link>}</p>}
        {stage && hasBrand && <BrandStage mark={mark} kit={kit} vertical={vertical} />}
        <fieldset className="bk-fieldset" disabled={!allowed || !hasBrand || disabled}><MarkControls value={{ ...mark, outro: !!settings.brand_outro }} onChange={patch} kit={kit} disabled={!allowed || !hasBrand || disabled} />
            {settings.brand_outro && hasBrand && <OutroControls style={settings.brand_outro_style ?? 'pop'} color={settings.brand_outro_color ?? '#FFD400'} kit={kit} kitUrl={kitUrl} vertical={vertical} disabled={!allowed || disabled}
                onChange={next => { if (next.style) change('brand_outro_style', next.style); if (next.color) change('brand_outro_color', next.color); }} />}</fieldset>
        <small className="bk-muted">{b('mp4Only')} {b('noCopyNote')}</small>
    </div>;
}

/** Background music picker with a listen button, volume and auto-ducking. */
export function MusicControls({ settings, change, disabled, tracks, allowed, billingUrl }: { settings: MediaSettings; change: Change; disabled: boolean; tracks: MusicTrack[]; allowed: boolean; billingUrl?: string }) {
    const b = useBrandText();
    const player = useRef<HTMLAudioElement | null>(null);
    const [playing, setPlaying] = useState('');
    useEffect(() => () => { player.current?.pause(); }, []);
    const current = tracks.find(track => track.id === settings.music_track);
    function listen() {
        if (!current) return;
        if (playing === current.id) { player.current?.pause(); setPlaying(''); return; }
        player.current?.pause();
        const audio = new Audio(current.url); audio.volume = 0.8; player.current = audio; setPlaying(current.id);
        audio.onended = () => setPlaying(''); void audio.play().catch(() => setPlaying(''));
    }
    return <div className="bk-panel">
        <header className="bk-panel-head"><StudioIcon name="headphones" /><div><strong>{b('music')}</strong><small>{b('musicHint')}</small></div></header>
        {!allowed && <Locked text={b('musicPaid')} billingUrl={billingUrl} />}
        {tracks.length === 0 ? <p className="bk-muted"><StudioIcon name="info" />{b('musicEmpty')}</p> : <fieldset className="bk-fieldset" disabled={!allowed || disabled}>
            <div className="bk-music-row"><div className="bk-field"><SelectField label={b('music')} value={settings.music_track ?? ''} disabled={!allowed || disabled} onChange={value => { player.current?.pause(); setPlaying(''); change('music_track', value); }}
                options={[{ value: '', label: b('noMusic') }, ...tracks.map(track => ({ value: track.id, label: track.title, detail: b(('mood_' + track.mood) as BrandWord) + ' · ' + formatTime(track.duration) }))]} /></div>
                <button type="button" className="bk-pill" disabled={!current} onClick={listen}><StudioIcon name={playing && playing === current?.id ? 'stop' : 'play'} />{b(playing && playing === current?.id ? 'stop' : 'listen')}</button></div>
            {current && <><label className="bk-field bk-range"><span>{b('musicVolume')}<b>{Math.round((settings.music_volume ?? 0.3) * 100)}%</b></span><input type="range" min={0.05} max={1} step={0.05} value={settings.music_volume ?? 0.3} onChange={e => change('music_volume', Number(e.target.value))} /></label>
                <label className={'bk-switch' + (settings.music_duck !== false ? ' is-on' : '')}><input type="checkbox" role="switch" checked={settings.music_duck !== false} onChange={e => change('music_duck', e.target.checked)} /><span><strong>{b('musicDuck')}</strong></span></label></>}
        </fieldset>}
        <small className="bk-muted">{b('mp4Only')}</small>
    </div>;
}

async function copyText(text: string) {
    try { await navigator.clipboard.writeText(text); return true; } catch {
        const area = document.createElement('textarea'); area.value = text; area.style.position = 'fixed'; area.style.opacity = '0'; document.body.appendChild(area); area.select();
        const ok = document.execCommand('copy'); area.remove(); return ok;
    }
}

function CopyBlock({ label, text, multiline = true }: { label: string; text: string; multiline?: boolean }) {
    const b = useBrandText();
    const [done, setDone] = useState(false);
    useEffect(() => { if (!done) return; const timer = setTimeout(() => setDone(false), 1600); return () => clearTimeout(timer); }, [done]);
    return <div className="bk-copy-block"><header><strong>{label}</strong><small>{b('chars', { n: [...text].length })}</small><button type="button" className={'bk-pill' + (done ? ' is-done' : '')} onClick={() => void copyText(text).then(setDone)}><StudioIcon name={done ? 'check' : 'copy'} />{b(done ? 'copied' : 'copy')}</button></header>{multiline ? <p>{text}</p> : <p className="is-line">{text}</p>}</div>;
}

/** Each language in its own name, so it reads right whatever the app language. */
const POST_LANGUAGES: [string, string][] = [['my', 'မြန်မာ'], ['en', 'English'], ['th', 'ไทย'], ['zh', '中文'], ['hi', 'हिन्दी'], ['ko', '한국어'], ['ja', '日本語'], ['es', 'Español'], ['id', 'Bahasa Indonesia'], ['vi', 'Tiếng Việt']];

/** Ready-to-copy post captions; polls while they are being written. */
export function PostKitPanel({ initial, allowed, billingUrl, clipTitles }: { initial?: PostKit | null; allowed: boolean; billingUrl?: string; clipTitles?: string[] }) {
    const b = useBrandText(), { error } = useMediaText(), toast = useToast();
    const [kit, setKit] = useState<PostKit | null>(initial ?? null);
    const [platform, setPlatform] = useState<'facebook' | 'tiktok' | 'youtube'>('facebook');
    const [language, setLanguage] = useState(initial?.language ?? 'my');
    const [busy, setBusy] = useState(false);
    useEffect(() => { setKit(initial ?? null); if (initial?.language) setLanguage(initial.language); }, [initial?.status, initial?.generatedAt, initial?.links.status]);
    const pending = !!kit && ['queued', 'running'].includes(kit.status);
    useEffect(() => {
        if (!kit || !pending) return;
        let stopped = false;
        const timer = setTimeout(() => { void mediaApi<{ postKit: PostKit | null }>(kit.links.status).then(data => { if (!stopped && data.postKit) setKit(data.postKit); }).catch(() => {}); }, 3000);
        return () => { stopped = true; clearTimeout(timer); };
    }, [kit, pending]);
    if (!allowed) return <section className="bk-card"><header className="bk-card-head"><StudioIcon name="sparkles" /><div><strong>{b('postKit')}</strong><small>{b('postKitHint')}</small></div></header><Locked text={b('postKitPaid')} billingUrl={billingUrl} /></section>;
    if (!kit) return null;
    async function rewrite() {
        if (!kit || busy) return;
        setBusy(true);
        try { const data = await mediaApi<{ postKit: PostKit }>(kit.links.regenerate, 'POST', { language }); setKit(data.postKit); }
        catch (e) { toast.error(failureCode(e) === 'post_kit_limit' ? b('limitReached') : error(failureCode(e))); }
        finally { setBusy(false); }
    }
    const result = kit.status === 'ready' ? kit.result : null;
    const shorts = !!result?.clips;
    const all = result ? (shorts ? [result.facebook, ...(result.clips ?? []).map(c => c.title + '\n' + c.caption)] : [result.facebook, result.tiktok, result.youtube_title, result.youtube_description, (result.youtube_tags ?? []).join(', ')]).filter(Boolean).join('\n\n———\n\n') : '';
    return <section className="bk-card" aria-live="polite">
        <header className="bk-card-head"><StudioIcon name="sparkles" /><div><strong>{b('postKit')}</strong><small>{b('postKitHint')}</small></div>
            {result && <button type="button" className="bk-pill" onClick={() => void copyText(all).then(ok => ok && toast.success(b('copied')))}><StudioIcon name="copy" />{b('copyAll')}</button>}</header>
        <div className="bk-postkit-tools"><div className="bk-field is-inline"><span>{b('language')}</span><SelectField label={b('language')} value={language} disabled={pending || busy} onChange={setLanguage} options={POST_LANGUAGES.map(([value, label]) => ({ value, label }))} /></div>
            <button type="button" className="bk-pill is-primary" disabled={pending || busy || (kit.regenerationsLeft <= 0 && kit.status !== 'failed')} onClick={() => void rewrite()}><StudioIcon name="refresh" className={busy ? 'is-spinning' : ''} />{b(kit.status === 'failed' ? 'tryAgain' : 'rewrite')}<small>{b('left', { n: kit.regenerationsLeft })}</small></button></div>
        {pending && <p className="bk-writing" role="status"><StudioIcon name="loader" className="is-spinning" />{b(['provider_rate_limit', 'provider_daily_limit'].includes(kit.errorCode ?? '') ? 'waitingGoogle' : 'writing')}</p>}
        {kit.status === 'failed' && <p className="bk-failed" role="alert"><StudioIcon name="alert" />{b('failed')} {error(kit.errorCode ?? 'processing_failed')}</p>}
        {result && !shorts && <>
            <div className="bk-platforms" role="tablist">{(['facebook', 'tiktok', 'youtube'] as const).map(key => <button key={key} type="button" role="tab" aria-selected={platform === key} className={platform === key ? 'is-selected' : ''} onClick={() => setPlatform(key)}>{key === 'facebook' ? 'Facebook' : key === 'tiktok' ? 'TikTok' : 'YouTube'}</button>)}</div>
            {platform === 'facebook' && <CopyBlock label="Facebook" text={result.facebook} />}
            {platform === 'tiktok' && <CopyBlock label="TikTok / Reels" text={result.tiktok ?? ''} />}
            {platform === 'youtube' && <><CopyBlock label={b('title')} text={result.youtube_title ?? ''} multiline={false} /><CopyBlock label={b('description')} text={result.youtube_description ?? ''} /><CopyBlock label={b('tags')} text={(result.youtube_tags ?? []).join(', ')} /></>}
        </>}
        {result && shorts && <>
            <CopyBlock label="Facebook" text={result.facebook} />
            {(result.clips ?? []).map(clip => <div key={clip.clip} className="bk-clip-captions"><h4>{b('clip', { n: clip.clip })}{clipTitles?.[clip.clip - 1] ? ' · ' + clipTitles[clip.clip - 1] : ''}</h4><CopyBlock label={'YouTube Shorts · ' + b('title')} text={clip.title} multiline={false} /><CopyBlock label={'TikTok / Reels · ' + b('caption')} text={clip.caption} /></div>)}
        </>}
    </section>;
}

/** A clean video to take frames from; start/end limit the frames to a clip of it. */
type ThumbSource = { label: string; video: string; start?: number; end?: number; fallback?: string };
const THUMB_FORMATS = { yt: [1280, 720], tt: [1080, 1920], fb: [1080, 1080] } as const;
const THUMB_COLORS = ['#FFD400', '#FFFFFF', '#FF3B30', '#34E0A1'];

function wrapLines(ctx: CanvasRenderingContext2D, text: string, maxWidth: number): string[] {
    const Segmenter = (Intl as unknown as { Segmenter?: new (l: string, o: { granularity: string }) => { segment: (t: string) => Iterable<{ segment: string }> } }).Segmenter;
    const tokens = Segmenter ? Array.from(new Segmenter('my', { granularity: 'word' }).segment(text), part => part.segment) : text.split(/(\s+)/);
    const lines: string[] = [];
    let line = '';
    for (const token of tokens) {
        if (token === '\n') { lines.push(line.trim()); line = ''; continue; }
        const next = line + token;
        if (ctx.measureText(next).width > maxWidth && line.trim()) { lines.push(line.trim()); line = token.trimStart(); }
        else line = next;
    }
    if (line.trim()) lines.push(line.trim());
    return lines;
}

/** Cover image for YouTube, TikTok/Reels or Facebook from a frame of the export, drawn in the browser. */
export function ThumbnailMaker({ sources, defaultTitle, logo, allowed, billingUrl, vertical = false }: { sources: ThumbSource[]; defaultTitle: string; logo?: BrandKit['logo']; allowed: boolean; billingUrl?: string; vertical?: boolean }) {
    const b = useBrandText();
    const [source, setSource] = useState(0), [time, setTime] = useState(3), [duration, setDuration] = useState(0);
    const [title, setTitle] = useState(defaultTitle), [layout, setLayout] = useState<'bottom' | 'center' | 'left'>('bottom');
    const [format, setFormat] = useState<keyof typeof THUMB_FORMATS>(vertical ? 'tt' : 'yt'), [color, setColor] = useState(THUMB_COLORS[0]), [withLogo, setWithLogo] = useState(!!logo);
    const video = useRef<HTMLVideoElement>(null), canvas = useRef<HTMLCanvasElement>(null), logoImage = useRef<HTMLImageElement | null>(null);
    const [ready, setReady] = useState(false), [fontsReady, setFontsReady] = useState(false);
    useEffect(() => { setTitle(current => current || defaultTitle); }, [defaultTitle]);
    useEffect(() => { void Promise.all(['800 64px "Padauk"', '800 64px "Noto Sans Myanmar Variable"'].map(font => document.fonts?.load(font).catch(() => []))).finally(() => setFontsReady(true)); }, []);
    useEffect(() => { if (!logo) return; const image = new Image(); image.onload = () => { logoImage.current = image; draw(); }; image.src = logo.url; }, [logo?.url]);
    const [fallen, setFallen] = useState(false);
    const clip = sources[source];
    const videoUrl = fallen && clip?.fallback ? clip.fallback : clip?.video;
    // A fallback (the export itself) is already cut to the clip, so its range is the whole file.
    const from = fallen ? 0 : clip?.start ?? 0, to = fallen ? duration : clip?.end ?? duration;
    const span = Math.max(0.1, to - from - 0.1);
    useEffect(() => { setReady(false); setFallen(false); setTime(Math.min(3, span)); }, [source]);
    useEffect(() => { const el = video.current; if (el && el.readyState >= 1) el.currentTime = from + Math.min(time, span); }, [time, from, span]);
    useEffect(() => { draw(); }, [title, layout, format, color, withLogo, ready, fontsReady]);
    function draw() {
        const el = video.current, target = canvas.current;
        if (!el || !target || el.readyState < 2) return;
        const [w, h] = THUMB_FORMATS[format];
        target.width = w; target.height = h;
        const ctx = target.getContext('2d'); if (!ctx) return;
        const sw = el.videoWidth, sh = el.videoHeight; if (!sw || !sh) return;
        const cover = Math.max(w / sw, h / sh);
        ctx.fillStyle = '#000'; ctx.fillRect(0, 0, w, h);
        ctx.drawImage(el, (w - sw * cover) / 2, (h - sh * cover) / 2, sw * cover, sh * cover);
        const shade = layout === 'bottom' ? ctx.createLinearGradient(0, h * 0.4, 0, h) : layout === 'left' ? ctx.createLinearGradient(0, 0, w * 0.75, 0) : null;
        if (shade) { shade.addColorStop(layout === 'left' ? 0 : 1, 'rgba(0,0,0,.82)'); shade.addColorStop(layout === 'left' ? 1 : 0, 'rgba(0,0,0,0)'); ctx.fillStyle = shade; ctx.fillRect(0, 0, w, h); }
        else { ctx.fillStyle = 'rgba(0,0,0,.38)'; ctx.fillRect(0, 0, w, h); }
        const short = Math.min(w, h), pad = Math.round(short * 0.06);
        const boxWidth = layout === 'left' ? w * 0.58 : w - pad * 2;
        let size = Math.round(short * (layout === 'center' ? 0.15 : 0.12));
        let lines: string[] = [];
        const font = (px: number) => `800 ${px}px "Padauk","Noto Sans Myanmar Variable","Segoe UI",Tahoma,sans-serif`;
        for (; size > short * 0.05; size -= 4) { ctx.font = font(size); lines = wrapLines(ctx, title.trim(), boxWidth); if (lines.length <= 3) break; }
        lines = lines.slice(0, 3);
        const lineHeight = size * 1.32, block = lineHeight * lines.length;
        const y0 = layout === 'bottom' ? h - pad - block : layout === 'center' ? (h - block) / 2 : (h - block) / 2;
        ctx.textBaseline = 'top'; ctx.textAlign = layout === 'center' ? 'center' : 'left'; ctx.lineJoin = 'round';
        lines.forEach((text, i) => {
            const x = layout === 'center' ? w / 2 : pad, y = y0 + i * lineHeight;
            ctx.lineWidth = Math.max(4, size * 0.14); ctx.strokeStyle = 'rgba(0,0,0,.92)'; ctx.strokeText(text, x, y);
            ctx.shadowColor = 'rgba(0,0,0,.55)'; ctx.shadowBlur = size * 0.25; ctx.shadowOffsetY = size * 0.05;
            ctx.fillStyle = i === 0 ? color : '#FFFFFF'; ctx.fillText(text, x, y);
            ctx.shadowColor = 'transparent'; ctx.shadowBlur = 0; ctx.shadowOffsetY = 0;
        });
        if (withLogo && logoImage.current) {
            const box = short * 0.13, image = logoImage.current, scale = Math.min(box / image.height, (box * 2.6) / image.width);
            ctx.drawImage(image, w - pad - image.width * scale, pad, image.width * scale, image.height * scale);
        }
    }
    function download() {
        draw();
        canvas.current?.toBlob(blob => { if (!blob) return; const url = URL.createObjectURL(blob); const a = document.createElement('a'); a.href = url; a.download = (title.trim().slice(0, 40).replace(/[\\/:*?"<>|]+/g, '') || 'thumbnail') + '-' + format + '.jpg'; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 2000); }, 'image/jpeg', 0.92);
    }
    const [cw, ch] = THUMB_FORMATS[format];
    if (!allowed) return <section className="bk-card"><header className="bk-card-head"><StudioIcon name="image" /><div><strong>{b('thumbnail')}</strong><small>{b('thumbnailHint')}</small></div></header><Locked text={b('thumbnailPaid')} billingUrl={billingUrl} /></section>;
    return <section className="bk-card">
        <header className="bk-card-head"><StudioIcon name="image" /><div><strong>{b('thumbnail')}</strong><small>{b('thumbnailHint')}</small></div></header>
        <div className="bk-thumb">
            <div className={'bk-thumb-canvas is-' + format} style={{ aspectRatio: cw + '/' + ch }}><canvas ref={canvas} width={cw} height={ch} aria-label={b('thumbnail')} />{!ready && <span className="bk-thumb-loading"><StudioIcon name="loader" className="is-spinning" /></span>}</div>
            <video ref={video} key={videoUrl} src={videoUrl} onError={() => { if (!fallen && clip?.fallback) { setFallen(true); setWithLogo(false); } }} preload="auto" muted playsInline hidden onLoadedMetadata={e => { const d = e.currentTarget.duration; const start = fallen ? 0 : clip?.start ?? 0; setDuration(d); e.currentTarget.currentTime = start + Math.min(time, Math.max(0.1, (fallen ? d : clip?.end ?? d) - start - 0.1)); }} onSeeked={() => { setReady(true); draw(); }} />
            <div className="bk-thumb-controls">
                {sources.length > 1 && <div className="bk-field"><span>{b('clipSource')}</span><SelectField label={b('clipSource')} value={String(source)} onChange={value => setSource(Number(value))} options={sources.map((item, i) => ({ value: String(i), label: item.label }))} /></div>}
                <label className="bk-field bk-range"><span>{b('frame')}<b>{formatTime(time)}</b></span><input type="range" min={0} max={span} step={0.1} value={Math.min(time, span)} onChange={e => setTime(Number(e.target.value))} /></label>
                <label className="bk-field"><span>{b('headline')}</span><textarea rows={2} maxLength={90} value={title} onChange={e => setTitle(e.target.value)} /></label>
                <div className="bk-field"><span>{b('layout')}</span><Chips label={b('layout')} value={layout} onChange={setLayout} options={[['bottom', b('layout_bottom')], ['center', b('layout_center')], ['left', b('layout_left')]]} /></div>
                <div className="bk-field"><span>{b('format')}</span><Chips label={b('format')} value={format} onChange={setFormat} options={[['yt', b('format_yt')], ['tt', b('format_tt')], ['fb', b('format_fb')]]} /></div>
                <div className="bk-field"><span>{b('color')}</span><div className="bk-swatches">{THUMB_COLORS.map(value => <button key={value} type="button" aria-label={value} aria-pressed={color === value} className={color === value ? 'is-selected' : ''} style={{ background: value }} onClick={() => setColor(value)} />)}</div></div>
                {logo && <label className={'bk-switch' + (withLogo ? ' is-on' : '')}><input type="checkbox" role="switch" checked={withLogo} onChange={e => setWithLogo(e.target.checked)} /><span><strong>{b('withLogo')}</strong></span></label>}
                <button type="button" className="bk-pill is-primary" disabled={!ready || !title.trim()} onClick={download}><StudioIcon name="download" />{b('downloadImage')}</button>
            </div>
        </div>
    </section>;
}

/** Large "your video is ready" banner at the top of a finished export, with the main download. */
export function ReadyBanner({ title, detail, download, downloadLabel, actions }: { title: string; detail: string; download?: string; downloadLabel: string; actions?: ReactNode }) {
    return <section className="bk-ready" role="status" aria-live="polite">
        <span className="bk-ready-icon"><StudioIcon name="check" /></span>
        <div className="bk-ready-text"><strong>{title}</strong><small>{detail}</small></div>
        <div className="bk-ready-actions">{actions}{download && <a className="bk-pill is-primary bk-ready-download" href={download}><StudioIcon name="download" />{downloadLabel}</a>}</div>
    </section>;
}

/** Post captions + thumbnail shown under a finished export. */
export function PostKitSection({ children }: { children: ReactNode }) {
    return <div className="bk-after-export">{children}</div>;
}
