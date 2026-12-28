<?php
    $appName    = config('name', 'Srin Engine');
    $appVersion = config('version', \Core\Igniter::VERSION);
    $appEnv     = (string) config('env', 'production');
    $bootTime   = \Core\Igniter::elapsed();
    $memUsage   = \Core\Igniter::memory();
    $docsUrl    = 'https://deadxfire.github.io/srin-documentation/';
    $repoUrl    = 'https://github.com/deadxfire/srin';
    $authorUrl  = 'https://github.com/deadxfire';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>[[ $title ?? ($appName . ' — Welcome') ]]</title>
    <link rel="icon" type="image/svg+xml" href="[[ asset('/favicon.svg') ]]">
    <link rel="alternate icon" href="[[ asset('/favicon.ico') ]]">
    <script nonce="[[ csp_nonce() ]]">
        (function () {
            try {
                var saved = localStorage.getItem('srin-theme');
                if (saved === 'dark' || saved === 'light') {
                    document.documentElement.setAttribute('data-theme', saved);
                } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.setAttribute('data-theme', 'dark');
                } else {
                    document.documentElement.setAttribute('data-theme', 'light');
                }
            } catch (e) {
                document.documentElement.setAttribute('data-theme', 'light');
            }
        })();
    </script>
    <style nonce="[[ csp_nonce() ]]">
        :root {
            --brand-navy: #04044a;
            --brand-magenta: #f501cc;
            --brand-indigo: #3e3aea;
            --brand-cyan: #02f7fc;

            /* Light Theme */
            --bg: #f4f6fb;
            --card: #ffffff;
            --surface: #f7f8fc;
            --border: rgba(4, 4, 74, 0.09);
            --border-hover: rgba(62, 58, 234, 0.32);
            --text: #0b0d2c;
            --text-secondary: #4f5574;
            --text-muted: #7c82a0;
            --accent: #3e3aea;
            --accent-bg: rgba(62, 58, 234, 0.07);
            --shadow: 0 24px 60px -24px rgba(4, 4, 74, 0.16), 0 4px 16px -6px rgba(4, 4, 74, 0.06);
            --grid: rgba(4, 4, 74, 0.032);
            --btn-primary-bg: #04044a;
            --btn-primary-text: #ffffff;
            --btn-primary-hover: #14146b;

            --font-sans: -apple-system, BlinkMacSystemFont, "Segoe UI", Inter, Roboto, "Helvetica Neue", Arial, sans-serif;
            --font-mono: ui-monospace, SFMono-Regular, "Cascadia Code", Menlo, Monaco, Consolas, monospace;
        }

        [data-theme="dark"] {
            --bg: #050616;
            --card: #0b0d24;
            --surface: #111433;
            --border: rgba(255, 255, 255, 0.085);
            --border-hover: rgba(2, 247, 252, 0.35);
            --text: #f3f5ff;
            --text-secondary: #a7afd1;
            --text-muted: #6f789e;
            --accent: #56f4ff;
            --accent-bg: rgba(2, 247, 252, 0.08);
            --shadow: 0 30px 80px -24px rgba(0, 0, 0, 0.75);
            --grid: rgba(255, 255, 255, 0.025);
            --btn-primary-bg: linear-gradient(135deg, #f74dd9 0%, #7577ff 50%, #40f9ff 100%);
            --btn-primary-text: #05051f;
            --btn-primary-hover: #ffffff;
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        html, body { height: 100%; }

        body {
            font-family: var(--font-sans);
            background-color: var(--bg);
            color: var(--text);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 28px 20px;
            position: relative;
            overflow-x: hidden;
            -webkit-font-smoothing: antialiased;
            transition: background-color 0.25s ease, color 0.25s ease;
            background-image:
                linear-gradient(to right, var(--grid) 1px, transparent 1px),
                linear-gradient(to bottom, var(--grid) 1px, transparent 1px);
            background-size: 44px 44px;
        }

        /* Soft top ambient wash */
        body::before {
            content: "";
            position: fixed;
            inset: 0;
            pointer-events: none;
            background:
                radial-gradient(600px 320px at 20% 0%, rgba(245, 1, 204, 0.07), transparent 70%),
                radial-gradient(600px 320px at 80% 100%, rgba(2, 247, 252, 0.08), transparent 70%);
            z-index: 0;
        }

        .logo-for-light { display: block; }
        .logo-for-dark  { display: none; }
        [data-theme="dark"] .logo-for-light { display: none; }
        [data-theme="dark"] .logo-for-dark  { display: block; }

        /* Top bar (floating subtle controls) */
        .top-controls {
            position: fixed;
            top: 18px;
            right: 20px;
            display: flex;
            align-items: center;
            gap: 8px;
            z-index: 20;
        }

        .theme-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            border-radius: 999px;
            border: 1px solid var(--border);
            background: var(--card);
            color: var(--text-secondary);
            cursor: pointer;
            box-shadow: 0 4px 12px -4px rgba(4, 4, 74, 0.12);
            transition: all 0.2s ease;
        }

        .theme-btn:hover {
            color: var(--text);
            border-color: var(--border-hover);
            transform: translateY(-1px);
        }

        .icon-sun { display: none; }
        .icon-moon { display: block; }
        [data-theme="dark"] .icon-sun { display: block; }
        [data-theme="dark"] .icon-moon { display: none; }

        /* Main Welcome Shell */
        .shell {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 960px;
        }

        .welcome-card {
            display: grid;
            grid-template-columns: 1.18fr 0.82fr;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 22px;
            overflow: hidden;
            box-shadow: var(--shadow);
            transition: background-color 0.25s ease, border-color 0.25s ease;
        }

        /* Left Column: Welcome Info & Getting Started Links */
        .welcome-main {
            padding: 44px 44px 40px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .brand-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 26px;
        }

        .brand-left {
            display: inline-flex;
            align-items: center;
            gap: 11px;
            text-decoration: none;
            color: var(--text);
            font-weight: 750;
            font-size: 1.05rem;
            letter-spacing: -0.02em;
        }

        .brand-left img {
            width: 32px;
            height: 32px;
            border-radius: 8px;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-family: var(--font-mono);
            font-size: 0.74rem;
            font-weight: 600;
            color: var(--text-secondary);
            background: var(--surface);
            border: 1px solid var(--border);
            padding: 4px 10px;
            border-radius: 999px;
        }

        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #10b981;
            box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.2);
        }

        h1 {
            font-size: clamp(1.75rem, 3vw, 2.15rem);
            font-weight: 800;
            letter-spacing: -0.03em;
            line-height: 1.18;
            margin-bottom: 10px;
        }

        .subtitle {
            color: var(--text-secondary);
            font-size: 0.96rem;
            line-height: 1.6;
            margin-bottom: 26px;
            max-width: 440px;
        }

        .subtitle code {
            font-family: var(--font-mono);
            font-size: 0.84em;
            background: var(--surface);
            border: 1px solid var(--border);
            padding: 1px 6px;
            border-radius: 5px;
            color: var(--text);
        }

        /* Compact vertical step/resource list */
        .resource-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-bottom: 28px;
        }

        .resource-item {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 13px 15px;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: var(--surface);
            text-decoration: none;
            color: inherit;
            transition: border-color 0.18s ease, transform 0.18s ease, background-color 0.18s ease;
        }

        a.resource-item:hover {
            border-color: var(--border-hover);
            background: var(--card);
            transform: translateX(2px);
        }

        .resource-icon {
            width: 36px;
            height: 36px;
            border-radius: 9px;
            background: var(--accent-bg);
            color: var(--accent);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .resource-body { flex: 1; min-width: 0; }

        .resource-title {
            font-size: 0.92rem;
            font-weight: 650;
            color: var(--text);
            margin-bottom: 1px;
        }

        .resource-desc {
            font-size: 0.82rem;
            color: var(--text-muted);
            line-height: 1.4;
        }

        .resource-desc code {
            font-family: var(--font-mono);
            font-size: 0.92em;
            color: var(--text-secondary);
        }

        .resource-arrow {
            color: var(--text-muted);
            flex-shrink: 0;
            transition: transform 0.18s ease, color 0.18s ease;
        }

        a.resource-item:hover .resource-arrow {
            color: var(--accent);
            transform: translate(2px, -2px);
        }

        /* Action Row */
        .actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.88rem;
            font-weight: 650;
            padding: 10px 18px;
            border-radius: 10px;
            text-decoration: none;
            border: 1px solid transparent;
            transition: transform 0.18s ease, box-shadow 0.2s ease, opacity 0.18s ease, border-color 0.18s ease;
        }

        .btn:hover { transform: translateY(-1px); }

        .btn-primary {
            background: var(--btn-primary-bg);
            color: var(--btn-primary-text);
            box-shadow: 0 8px 20px -10px rgba(4, 4, 74, 0.55);
        }

        .btn-primary:hover { opacity: 0.94; }

        .btn-ghost {
            background: transparent;
            color: var(--text-secondary);
            border-color: var(--border);
        }

        .btn-ghost:hover {
            color: var(--text);
            border-color: var(--border-hover);
            background: var(--surface);
        }

        /* Right Column: Deep Srin Brand Panel */
        .brand-panel {
            position: relative;
            background: linear-gradient(155deg, #04044a 0%, #090b3f 48%, #04133a 100%);
            color: #ffffff;
            padding: 40px 32px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            text-align: center;
            overflow: hidden;
        }

        .brand-panel::before {
            content: "";
            position: absolute;
            width: 340px;
            height: 340px;
            top: -120px;
            right: -110px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(245, 1, 204, 0.42), rgba(62, 58, 234, 0.18) 52%, transparent 72%);
            pointer-events: none;
        }

        .brand-panel::after {
            content: "";
            position: absolute;
            width: 320px;
            height: 320px;
            bottom: -130px;
            left: -100px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(2, 247, 252, 0.32), rgba(62, 58, 234, 0.12) 55%, transparent 74%);
            pointer-events: none;
        }

        .panel-top {
            position: relative;
            z-index: 1;
            font-family: var(--font-mono);
            font-size: 0.72rem;
            letter-spacing: 0.18em;
            text-transform: uppercase;
            color: rgba(255, 255, 255, 0.55);
        }

        .panel-center {
            position: relative;
            z-index: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            margin: 30px 0;
        }

        .panel-logo-glow {
            position: relative;
            display: inline-flex;
            margin-bottom: 24px;
        }

        .panel-logo-glow::before {
            content: "";
            position: absolute;
            inset: -16px;
            border-radius: 30px;
            background: linear-gradient(135deg, #f501cc 0%, #3e3aea 50%, #02f7fc 100%);
            filter: blur(28px);
            opacity: 0.55;
            z-index: -1;
        }

        .panel-logo-glow img {
            width: 112px;
            height: 112px;
            border-radius: 26px;
            box-shadow: 0 22px 48px -12px rgba(0, 0, 0, 0.6);
        }

        .panel-wordmark {
            font-size: 2.15rem;
            font-weight: 850;
            letter-spacing: 0.16em;
            line-height: 1;
            margin-bottom: 10px;
            background: linear-gradient(135deg, #ffffff 10%, #d9e6ff 55%, #7dfaff 100%);
            -webkit-background-clip: text;
            background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .panel-tagline {
            font-size: 0.88rem;
            color: rgba(219, 228, 255, 0.72);
            max-width: 220px;
            line-height: 1.5;
        }

        .panel-meta {
            position: relative;
            z-index: 1;
            width: 100%;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            padding-top: 18px;
            border-top: 1px solid rgba(255, 255, 255, 0.11);
        }

        .meta-cell { text-align: center; }

        .meta-label {
            display: block;
            font-size: 0.64rem;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: rgba(255, 255, 255, 0.45);
            margin-bottom: 3px;
        }

        .meta-value {
            font-family: var(--font-mono);
            font-size: 0.78rem;
            font-weight: 600;
            color: rgba(255, 255, 255, 0.92);
        }

        /* Subtle Footer Line */
        .welcome-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 16px;
            padding: 0 8px;
            font-size: 0.78rem;
            color: var(--text-muted);
        }

        .welcome-footer a {
            color: var(--text-secondary);
            text-decoration: none;
            font-weight: 500;
        }

        .welcome-footer a:hover { color: var(--text); text-decoration: underline; }

        .footer-right {
            font-family: var(--font-mono);
            font-size: 0.74rem;
        }

        /* Responsive */
        @media (max-width: 820px) {
            body { justify-content: flex-start; padding-top: 64px; }
            .welcome-card { grid-template-columns: 1fr; }
            .brand-panel { order: -1; padding: 36px 24px 28px; }
            .panel-center { margin: 20px 0; }
            .panel-logo-glow img { width: 88px; height: 88px; border-radius: 20px; }
            .panel-wordmark { font-size: 1.7rem; }
            .welcome-main { padding: 32px 24px 28px; }
            .welcome-footer { justify-content: center; text-align: center; }
        }
    </style>
</head>
<body>
    <div class="top-controls">
        <button type="button" class="theme-btn" id="themeToggle" aria-label="Toggle color theme" title="Toggle light/dark mode">
            <svg class="icon-moon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
            <svg class="icon-sun" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
        </button>
    </div>

    <main class="shell">
        <div class="welcome-card">
            <!-- Left Panel: Welcome Message & Starter Links -->
            <section class="welcome-main">
                <div>
                    <div class="brand-row">
                        <a href="[[ url('/') ]]" class="brand-left">
                            <img src="[[ asset('/images/logo-dark.svg') ]]" alt="Srin Engine" class="logo-for-light">
                            <img src="[[ asset('/images/logo-light.svg') ]]" alt="Srin Engine" class="logo-for-dark">
                            <span>[[ $appName ]]</span>
                        </a>
                        <span class="status-badge">
                            <span class="status-dot"></span>
                            v[[ $appVersion ]]
                        </span>
                    </div>

                    <h1>Welcome to Srin.</h1>
                    <p class="subtitle">
                        Your Core PHP project is installed and running cleanly.
                        Start by editing <code>Routes/link.php</code> or <code>Pages/welcome.srin.php</code>.
                    </p>

                    <div class="resource-list">
                        <a href="[[ $docsUrl ]]" target="_blank" rel="noopener noreferrer" class="resource-item">
                            <div class="resource-icon">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
                            </div>
                            <div class="resource-body">
                                <div class="resource-title">Documentation</div>
                                <div class="resource-desc">Official guides for routing, views, ORM, CLI &amp; security.</div>
                            </div>
                            <svg class="resource-arrow" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="7" y1="17" x2="17" y2="7"/><polyline points="7 7 17 7 17 17"/></svg>
                        </a>

                        <div class="resource-item">
                            <div class="resource-icon">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                            </div>
                            <div class="resource-body">
                                <div class="resource-title">Routes &amp; Pages</div>
                                <div class="resource-desc">Map links with <code>getlink()</code> and render views using native Srin tags.</div>
                            </div>
                        </div>

                        <div class="resource-item">
                            <div class="resource-icon">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/></svg>
                            </div>
                            <div class="resource-body">
                                <div class="resource-title">Srin CLI</div>
                                <div class="resource-desc">Scaffold quickly with <code>srin add controller</code>, <code>model</code>, or <code>command</code>.</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="actions">
                    <a href="[[ $docsUrl ]]" target="_blank" rel="noopener noreferrer" class="btn btn-primary">
                        Read Documentation
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="7" y1="17" x2="17" y2="7"/><polyline points="7 7 17 7 17 17"/></svg>
                    </a>
                    <a href="[[ $repoUrl ]]" target="_blank" rel="noopener noreferrer" class="btn btn-ghost">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 .5C5.65.5.5 5.65.5 12c0 5.08 3.29 9.39 7.86 10.91.58.11.79-.25.79-.56 0-.28-.01-1.02-.02-2-3.2.7-3.88-1.54-3.88-1.54-.52-1.33-1.28-1.69-1.28-1.69-1.05-.72.08-.7.08-.7 1.16.08 1.77 1.19 1.77 1.19 1.03 1.77 2.71 1.26 3.37.96.1-.75.4-1.26.73-1.55-2.56-.29-5.25-1.28-5.25-5.69 0-1.26.45-2.28 1.19-3.09-.12-.29-.52-1.46.11-3.05 0 0 .97-.31 3.18 1.18a11.1 11.1 0 0 1 5.8 0c2.21-1.49 3.18-1.18 3.18-1.18.63 1.59.23 2.76.11 3.05.74.81 1.19 1.83 1.19 3.09 0 4.42-2.69 5.4-5.26 5.68.41.36.78 1.06.78 2.14 0 1.55-.01 2.8-.01 3.18 0 .31.21.68.8.56A11.51 11.51 0 0 0 23.5 12C23.5 5.65 18.35.5 12 .5z"/></svg>
                        GitHub Repo
                    </a>
                </div>
            </section>

            <!-- Right Panel: Srin Brand Showcase -->
            <aside class="brand-panel" aria-label="Srin Engine Brand">
                <div class="panel-top">Core PHP Engine</div>

                <div class="panel-center">
                    <div class="panel-logo-glow">
                        <img src="[[ asset('/images/logo-light.svg') ]]" alt="Srin Engine Logo">
                    </div>
                    <div class="panel-wordmark">SRIN</div>
                    <p class="panel-tagline">Lightweight, secure &amp; fast by design.</p>
                </div>

                <div class="panel-meta">
                    <div class="meta-cell">
                        <span class="meta-label">PHP</span>
                        <span class="meta-value">[[ PHP_VERSION ]]</span>
                    </div>
                    <div class="meta-cell">
                        <span class="meta-label">Memory</span>
                        <span class="meta-value">[[ $memUsage ]]</span>
                    </div>
                    <div class="meta-cell">
                        <span class="meta-label">Mode</span>
                        <span class="meta-value">[[ ucfirst($appEnv) ]]</span>
                    </div>
                </div>
            </aside>
        </div>

        <footer class="welcome-footer">
            <span>Srin Engine &bull; Developed by <a href="[[ $authorUrl ]]" target="_blank" rel="noopener noreferrer">Arindam Makar</a></span>
            <span class="footer-right">Booted in [[ $bootTime ]]</span>
        </footer>
    </main>

    <script nonce="[[ csp_nonce() ]]">
        (function () {
            var toggle = document.getElementById('themeToggle');
            if (!toggle) return;
            toggle.addEventListener('click', function () {
                var current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
                var next = current === 'dark' ? 'light' : 'dark';
                document.documentElement.setAttribute('data-theme', next);
                try { localStorage.setItem('srin-theme', next); } catch (e) {}
            });
        })();
    </script>
</body>
</html>
