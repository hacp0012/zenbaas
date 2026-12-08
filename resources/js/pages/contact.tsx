import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowLeft,
    CheckCircle2,
    Mail,
    MessageSquare,
    Send,
    ShieldCheck,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { sendContact } from '@/actions/App/Http/Controllers/PublicPagesController';
import { PublicSiteShell } from '@/components/public-site-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { pricing } from '@/routes';
import type { Auth } from '@/types';

type FlashProps = {
    success?: string | null;
    error?: string | null;
};

export default function Contact({
    supportEmail,
    initialSubject = '',
}: {
    supportEmail: string | null;
    initialSubject?: string;
}) {
    const { auth, flash } = usePage<{ auth: Auth; flash?: FlashProps }>().props;
    const user = auth?.user;

    const { data, setData, post, processing, errors, reset } = useForm({
        name: user?.name ?? '',
        email: user?.email ?? '',
        subject: initialSubject,
        message: '',
    });

    function handleSubmit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        post(sendContact.url(), {
            preserveScroll: true,
            onSuccess: () => {
                reset('subject', 'message');
            },
        });
    }

    return (
        <>
            <Head title="Contact — Zenbase">
                <meta
                    head-key="description"
                    name="description"
                    content="Contactez l'équipe Zenbase pour toute question technique, demande d'extension de quotas ou déploiement personnalisé."
                />
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link
                    rel="preconnect"
                    href="https://fonts.gstatic.com"
                    crossOrigin="anonymous"
                />
                <link
                    href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@600;700&family=Geist:wght@400;500;600&family=Geist+Mono:wght@500&display=swap"
                    rel="stylesheet"
                />
            </Head>

            <PublicSiteShell activePage="contact">
                <section className="px-4 py-14 sm:px-6 sm:py-20">
                    <div className="mx-auto max-w-4xl">
                        <div className="grid gap-8 lg:grid-cols-12 lg:items-start">
                            {/* Left Info Column */}
                            <div className="space-y-5 lg:col-span-5">
                                <span className="zb-badge--brand-pill zb-label-sm inline-flex items-center gap-1.5 px-3 py-1">
                                    <MessageSquare className="size-3.5" />
                                    Contact &amp; Quotas
                                </span>

                                <div className="space-y-2.5">
                                    <h1 className="zb-headline-lg">
                                        Parlons de votre projet
                                    </h1>
                                    <p className="zb-body-md text-[var(--zb-on-surface-variant)]">
                                        Besoin d&apos;augmenter vos quotas
                                        (stockage, Web Functions, connexions
                                        Realtime, appareils Push) ou d&apos;un
                                        accompagnement technique ? Envoyez-nous
                                        un message, il est transmis directement
                                        à notre équipe support.
                                    </p>
                                </div>

                                <div className="space-y-3 rounded-2xl border-0 bg-[var(--zb-surface-low)] p-5">
                                    {supportEmail && (
                                        <div className="flex items-start gap-3">
                                            <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                                <Mail className="size-4" />
                                            </span>
                                            <div className="min-w-0">
                                                <p className="text-xs font-semibold text-[var(--zb-on-surface)]">
                                                    E-mail direct
                                                </p>
                                                <a
                                                    href={`mailto:${supportEmail}`}
                                                    className="block truncate font-mono text-xs text-emerald-600 underline dark:text-emerald-400"
                                                >
                                                    {supportEmail}
                                                </a>
                                            </div>
                                        </div>
                                    )}

                                    <div className="flex items-start gap-3">
                                        <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                            <ShieldCheck className="size-4" />
                                        </span>
                                        <div>
                                            <p className="text-xs font-semibold text-[var(--zb-on-surface)]">
                                                Réponse directe par e-mail
                                            </p>
                                            <p className="mt-0.5 text-xs text-[var(--zb-on-surface-variant)]">
                                                Indiquez votre adresse e-mail de
                                                compte si vous demandez une
                                                extension de quotas afin
                                                d&apos;accélérer le traitement.
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <Link
                                    href={pricing()}
                                    className="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--zb-on-surface-variant)] transition hover:text-[var(--zb-on-surface)]"
                                >
                                    <ArrowLeft className="size-3.5" />
                                    Voir les quotas par défaut sur la page
                                    Tarifs
                                </Link>
                            </div>

                            {/* Right Contact Form Card */}
                            <div className="rounded-2xl border-0 bg-[var(--zb-surface-lowest)] p-6 shadow-[var(--zb-shadow-md)] sm:p-7 lg:col-span-7">
                                <h2 className="zb-title-lg">
                                    Envoyer un message
                                </h2>
                                <p className="zb-body-sm mt-1 text-[var(--zb-on-surface-variant)]">
                                    Tous les champs sont requis pour nous
                                    permettre de vous répondre efficacement.
                                </p>

                                {flash?.success && (
                                    <div
                                        role="status"
                                        className="mt-4 flex items-start gap-2.5 rounded-xl border-0 bg-emerald-500/10 p-3.5 text-xs text-emerald-800 dark:text-emerald-300"
                                    >
                                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                        <span>{flash.success}</span>
                                    </div>
                                )}

                                {flash?.error && (
                                    <div
                                        role="alert"
                                        className="mt-4 flex items-start gap-2.5 rounded-xl border-0 bg-red-500/10 p-3.5 text-xs text-red-800 dark:text-red-300"
                                    >
                                        <AlertCircle className="mt-0.5 size-4 shrink-0 text-red-600 dark:text-red-400" />
                                        <span>{flash.error}</span>
                                    </div>
                                )}

                                <form
                                    onSubmit={handleSubmit}
                                    className="mt-5 space-y-4"
                                    noValidate
                                >
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-1.5">
                                            <Label
                                                htmlFor="contact-name"
                                                className="text-xs font-semibold"
                                            >
                                                Nom complet
                                            </Label>
                                            <Input
                                                id="contact-name"
                                                name="name"
                                                type="text"
                                                value={data.name}
                                                onChange={(e) =>
                                                    setData(
                                                        'name',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Ex : Marie Curie"
                                                autoComplete="name"
                                                required
                                                aria-invalid={Boolean(
                                                    errors.name,
                                                )}
                                            />
                                            {errors.name && (
                                                <p className="text-xs text-red-600 dark:text-red-400">
                                                    {errors.name}
                                                </p>
                                            )}
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label
                                                htmlFor="contact-email"
                                                className="text-xs font-semibold"
                                            >
                                                Adresse e-mail
                                            </Label>
                                            <Input
                                                id="contact-email"
                                                name="email"
                                                type="email"
                                                value={data.email}
                                                onChange={(e) =>
                                                    setData(
                                                        'email',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="vous@exemple.com"
                                                autoComplete="email"
                                                required
                                                aria-invalid={Boolean(
                                                    errors.email,
                                                )}
                                            />
                                            {errors.email && (
                                                <p className="text-xs text-red-600 dark:text-red-400">
                                                    {errors.email}
                                                </p>
                                            )}
                                        </div>
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label
                                            htmlFor="contact-subject"
                                            className="text-xs font-semibold"
                                        >
                                            Sujet
                                        </Label>
                                        <Input
                                            id="contact-subject"
                                            name="subject"
                                            type="text"
                                            value={data.subject}
                                            onChange={(e) =>
                                                setData(
                                                    'subject',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Ex : Demande de quotas personnalisés"
                                            required
                                            aria-invalid={Boolean(
                                                errors.subject,
                                            )}
                                        />
                                        {errors.subject && (
                                            <p className="text-xs text-red-600 dark:text-red-400">
                                                {errors.subject}
                                            </p>
                                        )}
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label
                                            htmlFor="contact-message"
                                            className="text-xs font-semibold"
                                        >
                                            Message
                                        </Label>
                                        <textarea
                                            id="contact-message"
                                            name="message"
                                            rows={6}
                                            value={data.message}
                                            onChange={(e) =>
                                                setData(
                                                    'message',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Décrivez votre besoin (nombre d'applications, stockage, connexions Realtime, appareils Push, ou toute autre question)..."
                                            required
                                            aria-invalid={Boolean(
                                                errors.message,
                                            )}
                                            className="flex min-h-32 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40"
                                        />
                                        {errors.message && (
                                            <p className="text-xs text-red-600 dark:text-red-400">
                                                {errors.message}
                                            </p>
                                        )}
                                    </div>

                                    <div className="flex items-center justify-end pt-1">
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            <Send className="mr-2 size-4" />
                                            {processing
                                                ? 'Envoi en cours...'
                                                : 'Envoyer le message'}
                                        </Button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </section>
            </PublicSiteShell>
        </>
    );
}
