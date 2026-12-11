<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f7fb">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Daymark — Workforce attendance</title>
    <link rel="manifest" type="application/manifest+json" href="{{ asset('daymark.webmanifest') }}?v=1">
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=3">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=3">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('daymark-192.png') }}?v=1">
    <link id="theme-favicon" rel="icon" type="image/svg+xml" href="{{ asset('daymark.svg') }}?v=2" data-light-href="{{ asset('daymark.svg') }}?v=2" data-dark-href="{{ asset('nightmark.svg') }}?v=1">
    <script>
      (() => {
        const theme = localStorage.getItem('daymark.theme') === 'dark' ? 'dark' : 'light';
        document.documentElement.dataset.theme = theme;
      })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('styles.css') }}?v=31">
  </head>
  <body>
    <main id="app" class="app-shell" aria-live="polite">
      @auth
      <div class="loading-shell" role="status" aria-label="Loading Daymark">
        <span class="sr-only">Loading Daymark</span>
        <aside class="loading-sidebar" aria-hidden="true">
          <div class="skeleton skeleton-brand"></div>
          @for ($index = 0; $index < (auth()->user()->role === 'admin' ? 6 : 4); $index++)
            <div class="skeleton skeleton-nav"></div>
          @endfor
          <div class="loading-sidebar-footer">
            <div class="skeleton skeleton-help"></div>
            <div class="skeleton skeleton-avatar"></div>
            <div class="skeleton skeleton-profile"></div>
          </div>
        </aside>
        <section class="loading-main" aria-hidden="true">
          <header class="loading-topbar">
            <div class="skeleton skeleton-heading"></div>
            <div class="skeleton skeleton-avatar"></div>
          </header>
          <div class="loading-content">
            @if (auth()->user()->role === 'admin')
              <div class="skeleton skeleton-title"></div>
              <div class="skeleton skeleton-subtitle"></div>
              <div class="loading-stats">
                @for ($index = 0; $index < 4; $index++)
                  <div class="skeleton skeleton-stat"></div>
                @endfor
              </div>
              <div class="skeleton skeleton-panel-heading"></div>
              <div class="skeleton skeleton-panel"></div>
            @elseif (auth()->user()->role === 'student' && ! auth()->user()->course_id)
              <div class="skeleton skeleton-title"></div>
              <div class="skeleton skeleton-subtitle"></div>
              <section class="panel skeleton-form-card">
                <div class="panel-header"><div class="skeleton skeleton-panel-title"></div></div>
                <div class="skeleton-profile-form">
                  <div class="skeleton skeleton-photo"></div>
                  <div class="skeleton skeleton-input"></div>
                  <div class="skeleton skeleton-button"></div>
                </div>
              </section>
              <section class="panel skeleton-form-card">
                <div class="panel-header"><div class="skeleton skeleton-panel-title"></div></div>
                <div class="skeleton-password-form">
                  @for ($index = 0; $index < 3; $index++)
                    <div class="skeleton skeleton-input"></div>
                  @endfor
                  <div class="skeleton skeleton-button"></div>
                </div>
              </section>
            @else
              <section class="skeleton-banner">
                <div><div class="skeleton skeleton-banner-title"></div><div class="skeleton skeleton-banner-copy"></div><div class="skeleton skeleton-banner-copy short"></div></div>
                <div class="skeleton skeleton-banner-button"></div>
              </section>
              <section class="panel skeleton-scanner">
                <div class="panel-header"><div class="skeleton skeleton-panel-title"></div><div class="skeleton skeleton-panel-description"></div></div>
                <div class="skeleton-scanner-content"><div class="skeleton skeleton-camera"></div><div><div class="skeleton skeleton-panel-description"></div><div class="skeleton skeleton-button"></div></div></div>
              </section>
              <div class="loading-stats employee-stats">
                @for ($index = 0; $index < 4; $index++)
                  <div class="skeleton skeleton-stat"></div>
                @endfor
              </div>
              <div class="skeleton skeleton-panel-heading"></div>
              <div class="skeleton skeleton-panel"></div>
            @endif
          </div>
        </section>
        <nav class="loading-mobile-nav" aria-hidden="true">
          @for ($index = 0; $index < (auth()->user()->role === 'admin' ? 6 : 4); $index++)
            <div class="skeleton skeleton-mobile-nav"></div>
          @endfor
        </nav>
      </div>
      @else
      <div class="auth-layout loading-auth" role="status" aria-label="Loading sign-in">
        <span class="sr-only">Loading sign-in</span>
        <aside class="auth-aside loading-auth-aside" aria-hidden="true">
          <div class="skeleton skeleton-brand"></div>
          <div class="loading-auth-copy">
            <div class="skeleton skeleton-auth-eyebrow"></div>
            <div class="skeleton skeleton-auth-headline"></div>
            <div class="skeleton skeleton-auth-copy-line"></div>
            <div class="skeleton skeleton-auth-copy-line short"></div>
            <div class="skeleton skeleton-auth-feature"></div>
            <div class="skeleton skeleton-auth-feature"></div>
            <div class="skeleton skeleton-auth-feature"></div>
          </div>
          <div class="skeleton skeleton-auth-footer"></div>
        </aside>
        <section class="auth-main loading-auth-main" aria-hidden="true">
          <div class="skeleton skeleton-auth-brand"></div>
          <div class="loading-auth-card">
            <div class="skeleton skeleton-auth-title"></div>
            <div class="skeleton skeleton-auth-subtitle"></div>
            @unless (request()->query('reset_token'))
              <div class="skeleton skeleton-auth-note"></div>
            @endunless
            <div class="skeleton skeleton-auth-field"></div>
            @if (request()->query('reset_token'))
              <div class="skeleton skeleton-auth-field"></div>
              <div class="skeleton skeleton-auth-field"></div>
            @else
              <div class="skeleton skeleton-auth-field"></div>
            @endif
            <div class="skeleton skeleton-auth-button"></div>
            <div class="skeleton skeleton-auth-link"></div>
          </div>
        </section>
      </div>
      @endauth
    </main>
    <div id="toast" class="toast" role="status" aria-live="polite"></div>
    @vite('resources/js/app.js')
  </body>
</html>
