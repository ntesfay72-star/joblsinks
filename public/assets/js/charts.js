// Pure-JS SVG charts (no library). Colours come from CSS variables (--chart-1..6, --muted, --border)
// so they follow light/dark mode automatically — no re-render needed on theme change.
const NS = 'http://www.w3.org/2000/svg';
const PALETTE = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--chart-6)'];
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

function niceMax(v) {
  if (v <= 5) return 5;
  const p = 10 ** Math.floor(Math.log10(v));
  return Math.ceil(v / p) * p;
}
function svg(w, h, label, inner) {
  return `<svg xmlns="${NS}" viewBox="0 0 ${w} ${h}" role="img" aria-label="${esc(label)}" class="chart-svg" preserveAspectRatio="xMidYMid meet">${inner}</svg>`;
}
function axes(w, h, pad, max) {
  let out = '';
  for (let i = 0; i <= 4; i++) {
    const y = pad.t + ((h - pad.t - pad.b) * i) / 4;
    out += `<line x1="${pad.l}" x2="${w - pad.r}" y1="${y}" y2="${y}" stroke="var(--border)" stroke-width="1"/>`;
    out += `<text x="${pad.l - 6}" y="${y + 4}" text-anchor="end" font-size="11" fill="var(--muted)">${Math.round(max - (max * i) / 4)}</text>`;
  }
  return out;
}
function xLabels(labels, w, h, pad, every) {
  const step = (w - pad.l - pad.r) / Math.max(labels.length - 1, 1);
  return labels.map((l, i) => (i % every === 0
    ? `<text x="${pad.l + i * step}" y="${h - 8}" text-anchor="middle" font-size="11" fill="var(--muted)">${esc(l.slice(5) || l)}</text>` : '')).join('');
}

export function lineChart(el, { labels, values, label = '' }) {
  const w = 640, h = 260, pad = { l: 36, r: 12, t: 12, b: 28 };
  const max = niceMax(Math.max(...values, 0));
  const step = (w - pad.l - pad.r) / Math.max(values.length - 1, 1);
  const pts = values.map((v, i) => [pad.l + i * step, pad.t + (h - pad.t - pad.b) * (1 - v / max)]);
  const path = pts.map((p, i) => `${i ? 'L' : 'M'}${p[0].toFixed(1)},${p[1].toFixed(1)}`).join(' ');
  const area = `${path} L${pts[pts.length - 1][0]},${h - pad.b} L${pts[0][0]},${h - pad.b} Z`;
  const dots = pts.map((p, i) => `<circle cx="${p[0]}" cy="${p[1]}" r="3.5" fill="var(--chart-1)"><title>${esc(labels[i])}: ${values[i]}</title></circle>`).join('');
  el.innerHTML = svg(w, h, label, `${axes(w, h, pad, max)}
    <path d="${area}" fill="var(--chart-1)" opacity="0.12"/>
    <path d="${path}" fill="none" stroke="var(--chart-1)" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>
    ${values.length <= 40 ? dots : ''}${xLabels(labels, w, h, pad, Math.ceil(labels.length / 7))}`);
}

export function barChart(el, { labels, values, label = '' }) {
  const w = 640, h = 260, pad = { l: 36, r: 12, t: 12, b: 28 };
  const max = niceMax(Math.max(...values, 0));
  const slot = (w - pad.l - pad.r) / values.length;
  const bw = Math.min(36, slot * 0.62);
  const bars = values.map((v, i) => {
    const bh = (h - pad.t - pad.b) * (v / max);
    const x = pad.l + i * slot + (slot - bw) / 2;
    return `<rect x="${x}" y="${h - pad.b - bh}" width="${bw}" height="${Math.max(bh, 0)}" rx="4" fill="var(--chart-2)"><title>${esc(labels[i])}: ${v}</title></rect>
      <text x="${x + bw / 2}" y="${h - 8}" text-anchor="middle" font-size="10" fill="var(--muted)">${esc(labels[i])}</text>`;
  }).join('');
  el.innerHTML = svg(w, h, label, axes(w, h, pad, max) + bars);
}

function arcPath(cx, cy, r, r0, a0, a1) {
  const p = (rad, a) => [cx + rad * Math.cos(a), cy + rad * Math.sin(a)];
  const large = a1 - a0 > Math.PI ? 1 : 0;
  const [x0, y0] = p(r, a0), [x1, y1] = p(r, a1);
  if (!r0) return `M${cx},${cy} L${x0},${y0} A${r},${r} 0 ${large} 1 ${x1},${y1} Z`;
  const [x2, y2] = p(r0, a1), [x3, y3] = p(r0, a0);
  return `M${x0},${y0} A${r},${r} 0 ${large} 1 ${x1},${y1} L${x2},${y2} A${r0},${r0} 0 ${large} 0 ${x3},${y3} Z`;
}

function radial(el, { labels, values, label = '', names }, inner) {
  const w = 260, h = 260, cx = 130, cy = 130, r = 112;
  const total = values.reduce((s, v) => s + v, 0);
  let a = -Math.PI / 2;
  const slices = total === 0
    ? `<circle cx="${cx}" cy="${cy}" r="${r}" fill="none" stroke="var(--border)" stroke-width="${inner ? r - inner : 2}"/>`
    : values.map((v, i) => {
      if (!v) return '';
      const sweep = (v / total) * Math.PI * 2;
      // a full circle cannot be drawn as one arc; nudge it
      const d = arcPath(cx, cy, r, inner, a, a + Math.min(sweep, Math.PI * 2 - 0.0001));
      a += sweep;
      return `<path d="${d}" fill="${PALETTE[i % PALETTE.length]}" stroke="var(--surface)" stroke-width="2"><title>${esc(names[i])}: ${v} (${Math.round((v / total) * 100)}%)</title></path>`;
    }).join('');
  const center = inner ? `<text x="${cx}" y="${cy - 2}" text-anchor="middle" font-size="26" font-weight="700" fill="var(--text)">${total}</text>
      <text x="${cx}" y="${cy + 18}" text-anchor="middle" font-size="11" fill="var(--muted)">Σ</text>` : '';
  const legend = `<ul class="legend">${labels.map((l, i) => `<li><span class="sw" style="background:${PALETTE[i % PALETTE.length]}"></span>${esc(names[i])} <strong>${values[i]}</strong></li>`).join('')}</ul>`;
  el.innerHTML = `<div class="radial">${svg(w, h, label, slices + center)}${legend}</div>`;
}

/** names: translated display names parallel to labels. */
export const pieChart = (el, data) => radial(el, { ...data, names: data.names || data.labels }, 0);
export const doughnutChart = (el, data) => radial(el, { ...data, names: data.names || data.labels }, 66);
