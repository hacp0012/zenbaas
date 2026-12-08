import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import '../../css/welcome/welcome.css';
import AppLogoIcon from '@/components/app-logo-icon';
import { PublicNavbar, type PublicPageKey } from '@/components/public-navbar';
import { contact, dashboard, home, login, pricing } from '@/routes';
import type { Auth } from '@/types';

export function PublicSiteShell({
    activePage,
    children,
}: {
    activePage: PublicPageKey;
    children: ReactNode;
}) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const user = auth?.user;

    return (
        <div className="zb-landing">
            <PublicNavbar activePage={activePage} />

            <main className="zb-main">{children}</main>

            {/* Footer */}
            <footer className="zb-footer">
                <div className="zb-container-5xl zb-footer__inner">
                    <Link
                        href={home()}
                        className="zb-brand"
                        aria-label="Zenbase, retour à l’accueil"
                    >
                        <span className="zb-brand__mark" aria-hidden="true">
                            <AppLogoIcon />
                        </span>
                        <span className="zb-title-md zb-brand__name">
                            Zenbase
                        </span>
                    </Link>

                    <div className="zb-footer__links">
                        <Link
                            href={pricing()}
                            className="zb-footer__link zb-label-md"
                        >
                            Tarifs
                        </Link>
                        <Link
                            href={contact()}
                            className="zb-footer__link zb-label-md"
                        >
                            Contact
                        </Link>
                        <Link
                            href="/docs"
                            className="zb-footer__link zb-label-md"
                        >
                            Documentation
                        </Link>
                        <Link
                            href={user ? dashboard() : login()}
                            className="zb-footer__link zb-label-md"
                        >
                            Espace Client
                        </Link>
                    </div>
                </div>
            </footer>
        </div>
    );
}
