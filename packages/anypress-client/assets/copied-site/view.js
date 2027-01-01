// A copied website's moving parts (menus, rotating words, tabs and switches, answers that open, motion, windows), on
// WordPress's Interactivity API. Loaded only on pages that use them (CopiedBlocks and CopiedMenus enqueue it).
import { store, getContext, getElement, withScope } from '@wordpress/interactivity';

// Phone menu: one dropdown open at a time, as on the site.
const { state: nav } = store('anypress/copy-nav', {
  state: { open: '', get isOpen() { return nav.open === getContext().id; } },
  actions: { toggle() { const { id } = getContext(); nav.open = nav.open === id ? '' : id; } },
});

// Words that take turns in one place (a headline's rotating words), each change replaying the site's own entrance.
store('anypress/copy-rotate', {
  state: { get word() { const c = getContext(); return c.words[c.i]; } },
  callbacks: {
    start() {
      const c = getContext(); const { ref } = getElement();
      const timer = setInterval(withScope(() => {
        c.i = (c.i + 1) % c.words.length;
        requestAnimationFrame(() => ref.getAnimations().forEach((a) => { a.cancel(); a.play(); }));
      }), c.ms);
      return () => clearInterval(timer);
    },
  },
});

// A part with several states (tabs, a switch, show more): the state its buttons pick.
const { state: sw } = store('anypress/copy-switch', {
  state: {
    on: {},
    get shown() { const c = getContext(); return (sw.on[c.group] ?? c.first) === c.k; },
    get picked() { const c = getContext(); const d = c.div || 1; return Math.floor((sw.on[c.group] ?? c.first) / d) === Math.floor(c.pick / d); },
    get cls() { const c = getContext(); return sw.picked ? c.on : c.off; },
  },
  actions: {
    pick() { const c = getContext(); sw.on[c.group] = c.pick; },
    choose(event) { const c = getContext(); sw.on[c.group] = event.target.selectedIndex * (c.div || 1); },
  },
  callbacks: {
    follow() { const c = getContext(); const { ref } = getElement(); const i = Math.floor((sw.on[c.group] ?? c.first) / (c.div || 1)); if (ref.selectedIndex !== i) ref.selectedIndex = i; },
  },
});

// Answers that open and close, each on its own; from a screen width they all start open, as on the site.
const { state: ex } = store('anypress/copy-expand', {
  state: {
    open: {},
    no: false,
    get isOpen() {
      const c = getContext(); const v = ex.open[c.id];
      if (v !== undefined) return v;
      return c.from ? window.matchMedia(`(min-width: ${c.from}px)`).matches : !!c.first;
    },
    get icon() { const c = getContext(); return ex.isOpen ? c.iconOpen : c.iconShut; },
  },
  actions: { toggle() { const c = getContext(); ex.open[c.id] = !ex.isOpen; } },
});

// Motion as on the site, left out for visitors who turn motion off. Each piece has a computer-screen look (d) and a
// phone look (m), read from the site at both widths.
const calm = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const forWidth = (v) => (v && (window.innerWidth >= 1024 ? v.d || null : v.m || null));
const read = (el, name) => { try { return JSON.parse(el.getAttribute('data-anypress-' + name) || 'null'); } catch { return null; } };
// A look between two looks: every number in one moved toward the same number in the other.
const between = (a, b, t) => {
  if (a === b || !a || !b) return t < 0.5 ? a : b;
  const na = a.match(/-?[\d.]+(e-?\d+)?/g) || []; const nb = b.match(/-?[\d.]+(e-?\d+)?/g) || [];
  if (na.length !== nb.length || a.replace(/-?[\d.]+(e-?\d+)?/g, '#') !== b.replace(/-?[\d.]+(e-?\d+)?/g, '#')) return t < 0.5 ? a : b;
  let i = 0; return a.replace(/-?[\d.]+(e-?\d+)?/g, () => { const v = +na[i] + (+nb[i] - +na[i]) * t; i++; return String(Math.round(v * 1000) / 1000); });
};
const apply = (el, frames, p) => {
  let i = frames.findIndex(([at]) => at >= p); if (i <= 0) i = Math.max(1, i < 0 ? frames.length - 1 : 1);
  const [p0, a] = frames[i - 1]; const [p1, b] = frames[i]; const t = p1 > p0 ? Math.min(1, Math.max(0, (p - p0) / (p1 - p0))) : 1;
  for (const k of ['opacity', 'transform', 'filter', 'clipPath', 'visibility']) { const v = between(a[k] || '', b[k] || '', t); el.style[k] = v; }
};
store('anypress/copy-motion', {
  callbacks: {
    // A piece whose look follows the scroll: its look at each point of the screen its top passes, eased toward that
    // look over the same moment the site takes (GSAP's scrub).
    reveal() {
      const { ref } = getElement(); const r = forWidth(read(ref, 'reveal'));
      if (!r || !r.f || r.f.length < 2 || calm()) return;
      const tau = Math.max(1, (r.lag || 0) / 3);
      let now = null; let last = 0; let running = false;
      const step = (t) => {
        const goal = ref.getBoundingClientRect().top / window.innerHeight;
        const dt = last ? t - last : 16; last = t;
        now = now === null || !r.lag ? goal : now + (goal - now) * (1 - Math.exp(-dt / tau));
        apply(ref, r.f, now);
        if (Math.abs(goal - now) > 0.0005) requestAnimationFrame(step); else { running = false; last = 0; }
      };
      const go = () => { if (!running) { running = true; requestAnimationFrame(step); } };
      window.addEventListener('scroll', go, { passive: true });
      go();
    },
    pin() {
      const { ref } = getElement(); const pin = forWidth(read(ref, 'pin'));
      if (!pin || !pin.extra || calm()) return;
      const child = ref.firstElementChild; if (!child) return;
      const pieces = [...ref.querySelectorAll('[data-anypress-frames]')].map((el) => [el, forWidth(read(el, 'frames'))]).filter(([, f]) => f && f.length > 1);
      const size = () => { ref.style.height = `${child.offsetHeight + pin.extra}px`; };
      Object.assign(child.style, { position: 'sticky', top: '0px' });
      size();
      const tau = Math.max(1, (pin.lag || 0) / 3);
      let now = null; let last = 0; let running = false;
      const step = (t) => {
        const goal = Math.min(1, Math.max(0, -ref.getBoundingClientRect().top / pin.extra));
        const dt = last ? t - last : 16; last = t;
        now = now === null || !pin.lag ? goal : now + (goal - now) * (1 - Math.exp(-dt / tau));
        for (const [el, f] of pieces) apply(el, f, now);
        if (Math.abs(goal - now) > 0.0005) requestAnimationFrame(step); else { running = false; last = 0; }
      };
      const onScroll = () => { if (!running) { running = true; requestAnimationFrame(step); } };
      window.addEventListener('scroll', onScroll, { passive: true });
      window.addEventListener('resize', () => { size(); onScroll(); });
      onScroll();
    },
  },
});

// A window the page opens (a course preview), opened from its link as on the site.
store('anypress/copy-dialog', {
  actions: {
    open(event) {
      // The window drawn for this screen width: the same window can be drawn once per layout, and only one shows.
      const { group } = getContext('anypress/copy-dialog');
      const d = [...document.querySelectorAll('dialog[data-anypress-window]')].find((x) => x.dataset.anypressWindow === group);
      if (!d || typeof d.showModal !== 'function') return;
      event.preventDefault();
      // The window lives where the site draws it for wide screens; on a phone that part is hidden, so it opens from the
      // page's top level instead (it shows on top of the page either way).
      if (!d.parentElement?.checkVisibility()) document.body.appendChild(d);
      d.showModal();
    },
  },
});
