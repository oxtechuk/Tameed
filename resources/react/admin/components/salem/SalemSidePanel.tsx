import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import {
    AlarmClock,
    ArrowUp,
    BarChart3,
    CornerDownLeft,
    Lightbulb,
    Maximize2,
    MessageSquarePlus,
    Sparkles,
    TrendingDown,
    UserPlus,
    X,
} from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { Markdown, ResultCard, type SalemConfig, useSalemChat } from './SalemChat';

interface Props {
    config: SalemConfig;
    onClose: () => void;
    /** Quick action "new lead": opens the page's own create form. */
    onCreateLead?: () => void;
    /** A question sent from outside the panel (e.g. a row's "ask about this lead"); a new id sends it once, in a fresh conversation. */
    request?: { id: number; text: string } | null;
}

/**
 * سالم docked next to a list page (Leads): greeting, suggested questions, quick actions, then the chat.
 * Same conversation API as /admin/salem, so conversations started here show up there too.
 */
export const SalemSidePanel: React.FC<Props> = ({ config, onClose, onCreateLead, request = null }) => {
    const { t, i18n } = useTranslation('admin');
    const { user } = useAuth();
    // سالم is the assistant's fixed (Arabic) name; written in Latin letters in the English UI.
    const name = i18n.language === 'en' ? 'Salem' : config.name;
    const { lines, ask, startNew, isSending } = useSalemChat();
    const [input, setInput] = useState('');
    const endRef = useRef<HTMLDivElement>(null);
    const firstName = (user?.name ?? '').trim().split(/\s+/)[0] ?? '';
    const disabled = !config.ready;

    useEffect(() => {
        endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, [lines, isSending]);

    // Each outside request is sent once (its id changes per click), even if the panel re-renders.
    const handledRequest = useRef<number | null>(null);
    useEffect(() => {
        if (!request || disabled || handledRequest.current === request.id) {
            return;
        }
        if (ask(request.text, true)) {
            handledRequest.current = request.id;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [request, disabled, isSending]);

    const submit = (text?: string) => {
        if (!disabled && ask(text ?? input)) {
            setInput('');
        }
    };

    const suggestions = [t('salem_panel.suggest_follow_up'), t('salem_panel.suggest_stuck'), t('salem_panel.suggest_best_source'), t('salem_panel.suggest_lost')];

    const actions: { key: string; icon: React.ElementType; label: string; run: () => void }[] = [
        { key: 'summary', icon: BarChart3, label: t('salem_panel.action_summary'), run: () => submit(t('salem_panel.prompt_summary')) },
        ...(onCreateLead ? [{ key: 'create', icon: UserPlus, label: t('salem_panel.action_create'), run: onCreateLead }] : []),
        { key: 'overdue', icon: AlarmClock, label: t('salem_panel.action_overdue'), run: () => submit(t('salem_panel.prompt_overdue')) },
        { key: 'lost', icon: TrendingDown, label: t('salem_panel.action_lost'), run: () => submit(t('salem_panel.prompt_lost')) },
    ];

    return (
        <aside className="flex h-full flex-col overflow-hidden rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] shadow-[var(--shadow-xs)]">
            {/* Header */}
            <div className="flex items-center gap-2 border-b border-[var(--border-default)] px-3 py-2.5">
                <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-[var(--tenant-primary)]/10">
                    <Sparkles className="h-4 w-4 text-[var(--tenant-primary)]" />
                </span>
                <span className="text-sm font-bold text-[var(--text-primary)]">{name}</span>
                <div className="ms-auto flex items-center gap-0.5 text-[var(--text-muted)]">
                    {lines.length > 0 && (
                        <button type="button" onClick={startNew} title={t('salem_panel.new_chat')} aria-label={t('salem_panel.new_chat')}
                            className="rounded-md p-1.5 hover:bg-[var(--surface-secondary)] hover:text-[var(--text-primary)]">
                            <MessageSquarePlus className="h-4 w-4" />
                        </button>
                    )}
                    <Link to="/admin/salem" title={t('salem_panel.open_full')} aria-label={t('salem_panel.open_full')}
                        className="rounded-md p-1.5 hover:bg-[var(--surface-secondary)] hover:text-[var(--text-primary)]">
                        <Maximize2 className="h-4 w-4" />
                    </Link>
                    <button type="button" onClick={onClose} title={t('common.close')} aria-label={t('common.close')}
                        className="rounded-md p-1.5 hover:bg-[var(--surface-secondary)] hover:text-[var(--text-primary)]">
                        <X className="h-4 w-4" />
                    </button>
                </div>
            </div>

            {/* Body */}
            <div className="flex-1 overflow-y-auto px-4 py-4">
                {disabled && (
                    <div className="mb-3 rounded-[var(--radius-md)] bg-amber-50 px-3 py-2 text-[11px] text-amber-800">
                        {config.is_admin ? t('salem_panel.not_ready_admin') : t('salem_panel.not_ready')}
                    </div>
                )}

                {lines.length === 0 ? (
                    <div className="flex min-h-full flex-col justify-between gap-4">
                        <div className="pt-1">
                            <Sparkles className="h-6 w-6 text-[var(--tenant-primary)]" />
                            <h2 className="mt-2 text-xl font-bold leading-snug text-[var(--text-primary)]">
                                {firstName ? t('salem_panel.greeting', { name: firstName }) : t('salem_panel.greeting_anonymous')}
                            </h2>
                            <p className="mt-1 text-xs text-[var(--text-secondary)]">
                                {config.can_view_all ? t('salem_panel.scope_all') : t('salem_panel.scope_own')}
                            </p>
                        </div>

                        <div className="space-y-2.5">
                            <div className="rounded-[var(--radius-md)] border border-[var(--border-default)] p-3">
                                <p className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold text-[var(--text-secondary)]">
                                    <Lightbulb className="h-3.5 w-3.5" /> {t('salem_panel.suggested')}
                                </p>
                                {suggestions.map((s) => (
                                    <button key={s} type="button" disabled={disabled} onClick={() => submit(s)}
                                        className="flex w-full items-start gap-2 rounded-md px-1.5 py-1 text-start text-xs leading-5 text-[var(--text-primary)] hover:bg-[var(--surface-secondary)] disabled:opacity-50">
                                        <CornerDownLeft className="mt-1 h-3.5 w-3.5 shrink-0 text-[var(--tenant-primary)] rtl:-scale-x-100" />
                                        <span>{s}</span>
                                    </button>
                                ))}
                            </div>

                            <div className={`grid gap-2 ${actions.length === 4 ? 'grid-cols-4' : 'grid-cols-3'}`}>
                                {actions.map(({ key, icon: Icon, label, run }) => (
                                    <button key={key} type="button" onClick={run} disabled={disabled && key !== 'create'}
                                        className="flex flex-col items-center gap-1 rounded-[var(--radius-md)] border border-[var(--border-default)] px-1 py-2 text-[11px] font-semibold text-[var(--text-primary)] hover:border-[var(--tenant-primary)] hover:bg-[var(--surface-secondary)] disabled:opacity-50">
                                        <Icon className="h-4 w-4 text-[var(--tenant-primary)]" />
                                        <span className="leading-tight text-center">{label}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                ) : (
                    <div className="space-y-3">
                        {lines.map((line, i) => (
                            <div key={i} className={`flex ${line.role === 'user' ? 'justify-start' : 'justify-end'}`}>
                                <div className={`max-w-[95%] rounded-2xl px-3 py-2 text-xs ${
                                    line.role === 'user'
                                        ? 'bg-[var(--tenant-primary)] text-white whitespace-pre-wrap'
                                        : 'w-full border border-[var(--border-default)] bg-[var(--surface-secondary)] text-[var(--text-primary)]'
                                }`}>
                                    {line.role === 'user' ? line.content : <Markdown text={line.content} />}
                                    {(line.cards ?? []).map((card, c) => <ResultCard key={c} card={card} compact />)}
                                </div>
                            </div>
                        ))}
                        {isSending && (
                            <div className="flex justify-end">
                                <div className="animate-pulse rounded-2xl border border-[var(--border-default)] bg-[var(--surface-secondary)] px-3 py-2 text-xs text-[var(--text-muted)]">
                                    {t('salem_panel.thinking', { name })}
                                </div>
                            </div>
                        )}
                        <div ref={endRef} />
                    </div>
                )}
            </div>

            {/* Composer */}
            <div className="border-t border-[var(--border-default)] p-3">
                <div className="rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-2 focus-within:border-[var(--tenant-primary)]">
                    <textarea
                        rows={2}
                        value={input}
                        disabled={disabled}
                        maxLength={4000}
                        onChange={(e) => setInput(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                submit();
                            }
                        }}
                        placeholder={t('salem_panel.input_ph', { name })}
                        className="w-full resize-none bg-transparent px-1 text-xs text-[var(--text-primary)] focus:outline-hidden disabled:opacity-50"
                    />
                    <div className="flex items-center justify-between">
                        <span className="text-[10px] text-[var(--text-muted)]">{config.replies_today}/{config.daily_limit}</span>
                        <button type="button" onClick={() => submit()} disabled={disabled || isSending || !input.trim()} aria-label={t('salem_panel.send')}
                            className="flex h-7 w-7 items-center justify-center rounded-full bg-[var(--tenant-primary)] text-white transition hover:brightness-110 disabled:opacity-40">
                            <ArrowUp className="h-4 w-4" />
                        </button>
                    </div>
                </div>
                <p className="mt-1.5 text-center text-[10px] text-[var(--text-muted)]">{t('salem_panel.disclaimer')}</p>
            </div>
        </aside>
    );
};

export default SalemSidePanel;
