<x-guest-layout>
    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <div class="mb-6">
        <p class="text-sm font-bold uppercase tracking-wide text-emerald-600">Masuk Aplikasi</p>
        <h2 class="mt-1 text-2xl font-bold text-gray-900">Assalamu'alaikum</h2>
        <p class="mt-1 text-sm text-gray-500">Gunakan akun pengurus untuk mengelola pengajuan SK3.</p>
    </div>

    <form method="POST" action="{{ route('login') }}">
        @csrf

        <!-- Username atau Email -->
        <div>
            <x-input-label for="login" value="Username atau Email" />
            <x-text-input id="login" class="block mt-1 w-full rounded-xl" type="text" name="login" :value="old('login')" required autofocus autocomplete="username" autocapitalize="none" />
            <x-input-error :messages="$errors->get('login')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full rounded-xl"
                            type="password"
                            name="password"
                            required autocomplete="current-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div class="block mt-4">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded border-gray-300 text-emerald-600 shadow-sm focus:ring-emerald-500" name="remember">
                <span class="ms-2 text-sm text-gray-600">Ingat saya</span>
            </label>
        </div>

        <div class="flex items-center justify-end mt-4">
            @if (Route::has('password.request'))
                <a class="text-sm font-medium text-emerald-700 hover:text-emerald-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500" href="{{ route('password.request') }}">
                    Lupa password?
                </a>
            @endif

            <x-primary-button class="ms-3 bg-emerald-700 hover:bg-emerald-800 focus:bg-emerald-800 active:bg-emerald-900">
                Masuk
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
