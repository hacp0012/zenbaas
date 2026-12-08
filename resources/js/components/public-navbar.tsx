import { Link, usePage } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { useAppearance } from '@/hooks/use-appearance';
import { contact, dashboard, home, login, pricing, register } from '@/routes';
import type { Auth } from '@/types';

export type PublicPageKey = 'home' | 'pricing' | 'contact';

export function PublicNavbar({ activePage }: { activePage?: PublicPageKey }) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const user = auth?.user;
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const isDark = resolvedAppearance === 'dark';

    const primaryCtaHref = user
        ? user.is_admin
            ? '/admin/dashboard'
            : dashboard()
        : register();
    const primaryCtaLabel = user
        ? user.is_admin
            ? 'Espace Admin'
            : 'Espace Client'
        : 'Créer un compte';

    return (
        <header className="zb-header">
            <div className="zb-container-5xl zb-header__bar">
                <Link
                    href={home()}
                    className="zb-brand"
                    aria-label="Zenbase, accueil"
                >
                    <span className="zb-brand__mark" aria-hidden="true">
                        <AppLogoIcon />
                    </span>
                    <span className="zb-title-md zb-brand__name">Zenbase</span>
                </Link>

                <nav aria-label="Navigation principale" className="zb-nav">
                    <Link
                        href={home()}
                        className={`zb-nav__link zb-label-md ${
                            activePage === 'home'
                                ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                : ''
                        }`}
                    >
                        Accueil
                    </Link>
                    <Link
                        href={pricing()}
                        className={`zb-nav__link zb-label-md ${
                            activePage === 'pricing'
                                ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                : ''
                        }`}
                    >
                        Tarifs
                    </Link>
                    <Link href="/docs" className="zb-nav__link zb-label-md">
                        Docs
                    </Link>
                    <Link
                        href={contact()}
                        className={`zb-nav__link zb-label-md ${
                            activePage === 'contact'
                                ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                : ''
                        }`}
                    >
                        Contact
                    </Link>
                </nav>

                <div className="zb-header__actions">
                    <button
                        type="button"
                        onClick={() =>
                            updateAppearance(isDark ? 'light' : 'dark')
                        }
                        aria-label={
                            isDark
                                ? 'Passer en mode clair'
                                : 'Passer en mode sombre'
                        }
                        className="zb-theme-toggle"
                    >
                        {isDark ? (
                            <Sun size={16} aria-hidden="true" />
                        ) : (
                            <Moon size={16} aria-hidden="true" />
                        )}
                    </button>

                    {user ? (
                        <Link
                            href={primaryCtaHref}
                            className="zb-btn-nav-primary zb-label-md"
                        >
                            {primaryCtaLabel}
                        </Link>
                    ) : (
                        <>
                            <Link
                                href={login()}
                                className="zb-btn-nav-secondary zb-label-md"
                            >
                                Connexion
                            </Link>
                            <Link
                                href={register()}
                                className="zb-btn-nav-primary zb-label-md"
                            >
                                Créer un compte
                            </Link>
                        </>
                    )}
                </div>
            </div>
        </header>
    );
}
