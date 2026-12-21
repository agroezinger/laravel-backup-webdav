{{-- Plain CSS on Filament's colour variables: the host app's Tailwind build does not know this package --}}
<style>
    .bw-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 1rem; }
    .bw-facts dt, .bw-list dt, .bw-muted, .bw-step small { color: var(--gray-500); font-size: .875rem; }
    .bw-facts dd { color: var(--gray-950); font-weight: 600; }
    .bw-steps { display: flex; flex-wrap: wrap; gap: .75rem 2rem; }
    .bw-step { display: flex; align-items: flex-start; gap: .5rem; font-size: .875rem; color: var(--gray-950); }
    .bw-step strong { display: block; font-weight: 600; }
    .bw-step small { display: block; min-height: 1.25rem; font-variant-numeric: tabular-nums; }
    .bw-icon { width: 1.25rem; height: 1.25rem; flex: none; }
    .bw-done .bw-icon { color: var(--success-600); }
    .bw-active .bw-icon { color: var(--primary-600); }
    .bw-paused .bw-icon { color: var(--warning-600); }
    .bw-failed .bw-icon { color: var(--danger-600); }
    .bw-waiting, .bw-waiting .bw-icon { color: var(--gray-500); }
    .bw-bar { height: .5rem; margin-top: 1rem; border-radius: 999px; overflow: hidden; background: var(--gray-200); }
    .bw-bar span { display: block; height: 100%; border-radius: inherit; background: var(--primary-600); transition: width .5s; }
    .bw-muted { margin-top: .5rem; font-variant-numeric: tabular-nums; }
    .bw-error { margin-top: .75rem; color: var(--danger-600); font-size: .875rem; white-space: pre-line; overflow-wrap: anywhere; }
    .bw-hint { margin-bottom: 1rem; color: var(--warning-700); font-size: .875rem; }
    .bw-list { display: grid; gap: .75rem; margin-top: 1.5rem; }
    .bw-list dd { color: var(--gray-950); font-size: .875rem; overflow-wrap: anywhere; }
    .bw-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .bw-tier + .bw-tier { margin-top: 1.25rem; }
    .bw-tier summary { display: flex; flex-wrap: wrap; gap: .25rem 1rem; align-items: baseline; cursor: pointer; font-size: .875rem; }
    .bw-tier summary::before { content: '▸'; color: var(--gray-500); }
    .bw-tier[open] summary::before { content: '▾'; }
    .bw-tier summary strong { color: var(--gray-950); font-weight: 600; }
    .bw-tier summary span { color: var(--gray-500); }
    .bw-tier ul { margin: .5rem 0 0 1.5rem; }
    .bw-tier li { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: .25rem 1rem; padding: .5rem 0; border-top: 1px solid var(--gray-200); color: var(--gray-950); font-size: .875rem; font-variant-numeric: tabular-nums; }
    .bw-tier .bw-path { font-weight: 500; overflow-wrap: anywhere; }
    .bw-tier .bw-comment { display: block; color: var(--gray-500); font-style: normal; overflow-wrap: anywhere; }
    .dark .bw-tier .bw-comment { color: var(--gray-400); }
    .bw-tier b { color: var(--warning-700); font-weight: 600; }
    .dark .bw-tier summary strong, .dark .bw-tier li { color: #fff; }
    .dark .bw-tier summary span, .dark .bw-tier summary::before { color: var(--gray-400); }
    .dark .bw-tier li { border-color: var(--gray-700); }
    .dark .bw-tier b { color: var(--warning-400); }
    .dark .bw-facts dd, .dark .bw-list dd, .dark .bw-step { color: #fff; }
    .dark .bw-facts dt, .dark .bw-list dt, .dark .bw-muted, .dark .bw-step small,
    .dark .bw-waiting, .dark .bw-waiting .bw-icon { color: var(--gray-400); }
    .dark .bw-bar { background: var(--gray-700); }
    .dark .bw-error { color: var(--danger-400); }
    .dark .bw-hint { color: var(--warning-400); }
</style>
