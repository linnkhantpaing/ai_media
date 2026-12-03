import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { MediaDialog, SelectField } from '@/components/media-workflow';
import { StudioIcon } from '@/components/studio-icon';
import { useBrandText, type BrandWord } from '@/lib/brand-i18n';
import { mediaApi, MediaApiError } from '@/lib/media-api';
import { useToast } from '@/lib/toast';
import type { BrandKit, OutroButton, OutroDesign, OutroTemplate } from '@/types/media';
import '../../css/end-card.css';

const GRADIENTS: Record<string, [string, string]> = {
    midnight: ['#0B1026', '#2B1E5C'], sunset: ['#3A0D2E', '#C2410C'], ocean: ['#04202E', '#0E6E8C'], gold: ['#140C02', '#5A3D0C'], neon: ['#07021A', '#3B0A5C'], mono: ['#050505', '#262626'],
};
const ACCENTS = ['#E9C46A', '#FFD400', '#FF3B5C', '#FF2BD6', '#00E5FF', '#34E0A1', '#7C6CFF', '#FFFFFF'];
const TEXTS = ['#FFFFFF', '#F5F0E6', '#FFD400', '#111111'];
const BUTTONS: OutroButton[] = ['like', 'follow', 'subscribe', 'share'];
const PRESETS = ['preset_end', 'preset_thanks', 'preset_soon', 'preset_next', 'preset_follow'] as const;

function Chips<T extends string | number>({ value, options, onChange, disabled, label }: { value: T; options: [T, string][]; onChange: (value: T) => void; disabled?: boolean; label: string }) {
    return <div className="ec-chips" role="group" aria-label={label}>{options.map(([key, text]) => <button key={String(key)} type="button" aria-pressed={value === key} className={value === key ? 'is-selected' : ''} disabled={disabled} onClick={() => onChange(key)}>{text}</button>)}</div>;
}

/** Looping, muted sample of a template (plays on hover in the gallery). */
function Sample({ template, autoplay = false }: { template: OutroTemplate; autoplay?: boolean }) {
    const video = useRef<HTMLVideoElement>(null);
    useEffect(() => { if (autoplay) void video.current?.play().catch(() => {}); }, [autoplay, template.sample]);
    return <video ref={video} className="ec-sample" src={template.sample} poster={template.poster} muted loop playsInline preload={autoplay ? 'auto' : 'none'}
        onMouseEnter={e => { if (!autoplay) void e.currentTarget.play().catch(() => {}); }} onMouseLeave={e => { if (!autoplay) { e.currentTarget.pause(); e.currentTarget.currentTime = 0; } }} />;
}

/** Gallery of end card templates, grouped by what they are for. */
function TemplateGallery({ open, onClose, templates, current, onPick }: { open: boolean; onClose: () => void; templates: OutroTemplate[]; current: string; onPick: (template: OutroTemplate) => void }) {
    const b = useBrandText();
    const [category, setCategory] = useState<'all' | OutroTemplate['category']>('all');
    const shown = templates.filter(template => category === 'all' || template.category === category);
    return <MediaDialog open={open} title={b('templates')} headerIcon="sparkles" className="ec-gallery-dialog" animated onClose={onClose}>
        <div className="ec-gallery">
            <Chips label={b('templates')} value={category} onChange={setCategory} options={[['all', b('cat_all')], ['end', b('cat_end')], ['social', b('cat_social')], ['teaser', b('cat_teaser')]]} />
            <div className="ec-grid">
                {shown.map(template => <button key={template.id} type="button" className={'ec-card' + (template.id === current ? ' is-current' : '')} onClick={() => { onPick(template); onClose(); }}>
                    <span className="ec-card-media"><Sample template={template} />{template.id === current && <span className="ec-badge"><StudioIcon name="check" />{b('inUse')}</span>}</span>
                    <span className="ec-card-body"><strong>{b(('tpl_' + template.id) as BrandWord)}</strong><small>{b(('tplHint_' + template.id) as BrandWord)}</small></span>
                </button>)}
                <div className="ec-card is-soon" aria-disabled="true"><span className="ec-card-media"><span className="ec-soon"><StudioIcon name="sparkles" /></span></span><span className="ec-card-body"><strong>{b('moreSoon')}</strong></span></div>
            </div>
        </div>
    </MediaDialog>;
}

/**
 * End card designer: the chosen template (sample loop), a gallery to change it, every option to
 * make it your own, and an exact preview rendered on the server with your logo and texts.
 */
export function EndCardDesigner({ design, onChange, kit, onKit, disabled = false, vertical = false, project }: {
    design: OutroDesign; onChange: (design: OutroDesign) => void; kit: BrandKit; onKit?: (kit: BrandKit) => void; disabled?: boolean; vertical?: boolean; project?: string;
}) {
    const b = useBrandText(), toast = useToast();
    const [gallery, setGallery] = useState(false);
    const [preview, setPreview] = useState<{ url: string; key: string } | null>(null);
    const [rendering, setRendering] = useState(false);
    const [backgrounds, setBackgrounds] = useState(kit.backgrounds);
    const [uploading, setUploading] = useState(false);
    const file = useRef<HTMLInputElement>(null);
    useEffect(() => { setBackgrounds(kit.backgrounds); }, [kit.backgrounds]);
    const templates = kit.templates;
    const template = templates.find(item => item.id === design.template) ?? templates[0];
    const key = JSON.stringify(design);
    const stale = !!preview && preview.key !== key;
    const patch = (next: Partial<OutroDesign>) => onChange({ ...design, ...next });
    async function renderPreview() {
        setRendering(true);
        try { const data = await mediaApi<{ url: string }>('/settings/brand/outro-preview', 'POST', { design, vertical, project }); setPreview({ url: data.url, key }); }
        catch (e) { toast.error(e instanceof MediaApiError ? Object.values(e.fields).flat().join(' ') || b('failed') : b('failed')); }
        finally { setRendering(false); }
    }
    async function upload(image: File) {
        setUploading(true);
        const form = new FormData(); form.append('background', image);
        try {
            const data = await mediaApi<{ brand: BrandKit }>('/settings/brand/backgrounds', 'POST', form);
            setBackgrounds(data.brand.backgrounds); onKit?.(data.brand);
            const added = data.brand.backgrounds.at(-1); if (added) patch({ background: 'image:' + added.id });
            toast.success(b('backgroundSaved'));
        } catch (e) { toast.error(e instanceof MediaApiError ? Object.values(e.fields).flat().join(' ') || b('failed') : b('failed')); }
        finally { setUploading(false); }
    }
    async function removeImage(id: string) {
        try {
            const data = await mediaApi<{ brand: BrandKit }>('/settings/brand/backgrounds/' + id, 'DELETE');
            setBackgrounds(data.brand.backgrounds); onKit?.(data.brand);
            if (design.background === 'image:' + id) patch({ background: 'blur' });
        } catch { toast.error(b('failed')); }
    }
    function toggleButton(button: OutroButton) {
        const on = design.buttons.includes(button);
        if (on) patch({ buttons: design.buttons.filter(item => item !== button) });
        else if (design.buttons.length < 2) patch({ buttons: [...design.buttons, button] });
    }
    if (!template) return null;
    return <div className="ec-designer">
        <div className="ec-stage-wrap">
            <div className={'ec-stage' + (vertical && preview ? ' is-vertical' : '')}>
                {preview ? <video key={preview.url} className="ec-sample" src={preview.url} controls playsInline onLoadedData={e => { const video = e.currentTarget; void video.play().catch(() => { video.muted = true; void video.play().catch(() => {}); }); }} /> : <Sample template={template} autoplay />}
                <span className="ec-stage-tag">{preview ? b('yourPreview') : b('sampleNote')} · {b(('tpl_' + template.id) as BrandWord)}</span>
                {rendering && <span className="ec-stage-busy"><StudioIcon name="loader" className="is-spinning" />{b('rendering')}</span>}
            </div>
            <div className="ec-stage-actions">
                <button type="button" className="ec-pill" disabled={disabled} onClick={() => setGallery(true)}><StudioIcon name="layers" />{b('changeTemplate')}</button>
                <button type="button" className="ec-pill is-primary" disabled={disabled || rendering || (!!preview && !stale)} onClick={() => void renderPreview()}><StudioIcon name={rendering ? 'loader' : 'play'} className={rendering ? 'is-spinning' : ''} />{b('previewMine')}</button>
            </div>
        </div>

        <fieldset className="ec-fields" disabled={disabled}>
            <label className="ec-field"><span>{b('headlineText')}</span><input value={design.headline} maxLength={40} placeholder={template.headline} onChange={e => patch({ headline: e.target.value })} />
                <div className="ec-presets">{PRESETS.map(key => <button key={key} type="button" onClick={() => patch({ headline: b(key) })}>{b(key)}</button>)}</div></label>
            <label className="ec-field"><span>{b('sublineText')}</span><input value={design.subline} maxLength={60} placeholder={template.subline || '—'} onChange={e => patch({ subline: e.target.value })} /></label>

            <div className="ec-field"><span>{b('buttonsLabel')}</span><div className="ec-chips">{BUTTONS.map(button => {
                const on = design.buttons.includes(button);
                return <button key={button} type="button" aria-pressed={on} className={on ? 'is-selected' : ''} disabled={!on && design.buttons.length >= 2} onClick={() => toggleButton(button)}>{b(('btn_' + button) as BrandWord)}</button>;
            })}</div></div>

            <div className="ec-field"><span>{b('background')}</span><div className="ec-backgrounds">
                <button type="button" aria-pressed={design.background === 'blur'} className={'ec-bg is-blur' + (design.background === 'blur' ? ' is-selected' : '')} onClick={() => patch({ background: 'blur' })} title={b('bg_blur')}><StudioIcon name="play" /><small>{b('bg_blur')}</small></button>
                {Object.entries(GRADIENTS).map(([name, [from, to]]) => <button key={name} type="button" aria-label={name} aria-pressed={design.background === 'gradient:' + name} className={'ec-bg' + (design.background === 'gradient:' + name ? ' is-selected' : '')} style={{ background: `linear-gradient(135deg,${from},${to})` }} onClick={() => patch({ background: 'gradient:' + name })} />)}
                {backgrounds.map(image => <span key={image.id} className="ec-bg-image"><button type="button" aria-pressed={design.background === 'image:' + image.id} className={'ec-bg' + (design.background === 'image:' + image.id ? ' is-selected' : '')} style={{ backgroundImage: `url(${image.url})` }} onClick={() => patch({ background: 'image:' + image.id })} aria-label={b('background')} />
                    <button type="button" className="ec-bg-remove" aria-label={b('removeBackground')} title={b('removeBackground')} onClick={() => void removeImage(image.id)}><StudioIcon name="close" /></button></span>)}
                {backgrounds.length < 6 && <button type="button" className="ec-bg is-add" disabled={uploading} onClick={() => file.current?.click()} title={b('uploadBackground')}><StudioIcon name={uploading ? 'loader' : 'plus'} className={uploading ? 'is-spinning' : ''} /><small>{b('uploadBackground')}</small></button>}
                <input ref={file} type="file" hidden accept="image/png,image/jpeg,image/webp" onChange={e => { const image = e.target.files?.[0]; e.target.value = ''; if (image) void upload(image); }} />
            </div></div>

            <div className="ec-row">
                <div className="ec-field"><span>{b('accent')}</span><div className="ec-swatches">{ACCENTS.map(color => <button key={color} type="button" aria-label={color} aria-pressed={design.accent === color} className={design.accent === color ? 'is-selected' : ''} style={{ '--swatch': color } as CSSProperties} onClick={() => patch({ accent: color })} />)}
                    <label className="ec-swatch-custom" title={b('accent')}><input type="color" value={design.accent} onChange={e => patch({ accent: e.target.value.toUpperCase() })} /><StudioIcon name="edit" /></label></div></div>
                <div className="ec-field"><span>{b('textColor')}</span><div className="ec-swatches">{TEXTS.map(color => <button key={color} type="button" aria-label={color} aria-pressed={design.text === color} className={design.text === color ? 'is-selected' : ''} style={{ '--swatch': color } as CSSProperties} onClick={() => patch({ text: color })} />)}</div></div>
            </div>

            <div className="ec-row">
                <div className="ec-field"><span>{b('duration')}</span><Chips label={b('duration')} value={design.duration} onChange={value => patch({ duration: value })} options={[[3, '3s'], [4, '4s'], [5, '5s']]} /></div>
                <div className="ec-field"><span>{b('sound')}</span><Chips label={b('sound')} value={design.sound} onChange={value => patch({ sound: value })} options={(['auto', 'chime', 'whoosh', 'boom', 'none'] as const).map(key => [key, b(('sound_' + key) as BrandWord)])} /></div>
            </div>
            <div className="ec-field"><span>{b('textAnimation')}</span><SelectField label={b('textAnimation')} value={design.animation} onChange={value => patch({ animation: value })} options={(['auto', 'letters', 'words', 'typewriter', 'tracking', 'fade', 'wipe'] as const).map(key => ({ value: key, label: b(('anim_' + key) as BrandWord) }))} /></div>
        </fieldset>

        <TemplateGallery open={gallery} onClose={() => setGallery(false)} templates={templates} current={design.template}
            onPick={picked => { onChange({ ...picked.defaults, headline: '', subline: '', duration: design.duration }); setPreview(null); }} />
    </div>;
}
