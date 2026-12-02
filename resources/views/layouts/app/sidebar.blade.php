<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.group heading="Ma recherche de stage" class="grid">
                    @if (auth()->user()->hasCompletedOnboarding())
                        <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                            Tableau de bord
                        </flux:sidebar.item>
                        @php($toReview = auth()->user()->jobApplications()->withStatus(\App\Enums\ApplicationStatus::PendingReview)->where(fn ($q) => $q->whereNotNull('hook')->orWhereNotNull('hook_error'))->count())
                        <flux:sidebar.item icon="check-badge" :href="route('review')" :current="request()->routeIs('review')" :badge="$toReview ?: null" wire:navigate>
                            À valider
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="queue-list" :href="route('applications')" :current="request()->routeIs('applications')" wire:navigate>
                            Candidatures
                        </flux:sidebar.item>
                        {{-- Vue pages: full page load (no wire:navigate) so that Vue mounts them --}}
                        <flux:sidebar.item icon="view-columns" :href="route('board')" :current="request()->routeIs('board')">
                            Suivi des réponses
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="chart-bar" :href="route('stats')" :current="request()->routeIs('stats')">
                            Statistiques
                        </flux:sidebar.item>
                    @endif
                    <flux:sidebar.item icon="user-circle" :href="route('onboarding')" :current="request()->routeIs('onboarding')" wire:navigate>
                        Mon profil de candidature
                    </flux:sidebar.item>
                </flux:sidebar.group>
            </flux:sidebar.nav>

            <flux:spacer />

            <flux:link :href="route('legal')" variant="subtle" class="px-2 text-xs">Mentions légales et confidentialité</flux:link>

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts(['nonce' => Vite::cspNonce()])
    </body>
</html>
