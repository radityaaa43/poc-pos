import ApplicationLogo from '@/Components/ApplicationLogo';
import Button from '@/Components/Dashboard/Button';
import { Menu } from '@headlessui/react';
import { Link } from '@inertiajs/react';
import { IconChevronDown } from '@tabler/icons-react';

const menuItem = (focus) =>
    `block w-full px-4 py-2 text-start text-sm text-slate-700 ${focus ? 'bg-slate-100' : ''}`;

export default function Authenticated({ user, header, children }) {
    const onDashboard = route().current('dashboard');

    return (
        <div className="min-h-screen bg-slate-100">
            <nav className="border-b border-slate-200 bg-white">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="flex justify-between items-center h-16">
                        <div className="flex items-center gap-6">
                            <Link href="/">
                                <ApplicationLogo className="block h-9 w-auto fill-current text-slate-800" />
                            </Link>

                            <Button
                                type="link"
                                href={route('dashboard')}
                                label="Dashboard"
                                className={onDashboard ? 'text-primary-700' : 'text-slate-600'}
                            />
                        </div>

                        <Menu as="div" className="relative">
                            <Menu.Button className="inline-flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-medium text-slate-600 hover:text-slate-900">
                                {user.name}
                                <IconChevronDown size={16} />
                            </Menu.Button>

                            <Menu.Items className="absolute right-0 z-50 mt-2 w-48 rounded-lg border border-slate-200 bg-white py-1 shadow-lg">
                                <Menu.Item>
                                    {({ focus }) => (
                                        <Link href={route('profile.edit')} className={menuItem(focus)}>
                                            Profile
                                        </Link>
                                    )}
                                </Menu.Item>
                                <Menu.Item>
                                    {({ focus }) => (
                                        <Link href={route('logout')} method="post" as="button" className={menuItem(focus)}>
                                            Log Out
                                        </Link>
                                    )}
                                </Menu.Item>
                            </Menu.Items>
                        </Menu>
                    </div>
                </div>
            </nav>

            {header && (
                <header className="bg-white shadow">
                    <div className="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">{header}</div>
                </header>
            )}

            <main>{children}</main>
        </div>
    );
}
