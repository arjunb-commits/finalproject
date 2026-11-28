// Generated music and effects (Web Audio). Nothing plays until the player presses "Start music".
let ctx = null, master = null, on = false, timer = null, step = 0, intensity = 0;
const hz = s => 523.25 * 2 ** (s / 12);
const MELODY = [0, 4, 7, 4, 9, 7, 4, 2, 0, 4, 7, 12, 9, 7, 4, -1];
function tone(f, t, d, type = 'triangle', v = 0.07) {
  const o = ctx.createOscillator(), g = ctx.createGain();
  o.type = type; o.frequency.value = f;
  g.gain.setValueAtTime(0.0001, t); g.gain.linearRampToValueAtTime(v, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + d);
  o.connect(g).connect(master); o.start(t); o.stop(t + d + 0.05);
}
function tick() {
  if (!on) return;
  const t = ctx.currentTime + 0.05, n = MELODY[step % 16];
  if (n >= 0) tone(hz(n), t, 0.35);
  if (intensity > 0.35 && step % 4 === 0) tone(hz(-24), t, 0.5, 'sine', 0.12);          // bass joins
  if (intensity > 0.7 && step % 2 === 1) tone(hz((n < 0 ? 7 : n) + 12), t, 0.2, 'sine', 0.04); // sparkle joins
  step++;
  timer = setTimeout(tick, (60 / (88 + intensity * 52) / 2) * 1000);
}
export const audio = {
  isOn() { return on; },
  toggle() {
    if (!ctx) { ctx = new (window.AudioContext || window.webkitAudioContext)(); master = ctx.createGain(); master.gain.value = 0.8; master.connect(ctx.destination); }
    on = !on;
    if (on) { ctx.resume(); step = 0; tick(); } else { clearTimeout(timer); ctx.suspend(); }
    return on;
  },
  setIntensity(x) { intensity = Math.max(0, Math.min(1, x)); },
  sfx(kind) {
    if (!on) return;
    const t = ctx.currentTime;
    if (kind === 'move') tone(880, t, 0.08, 'square', 0.03);
    if (kind === 'bad') tone(180, t, 0.15, 'sawtooth', 0.04);
  },
  win() {
    if (!on) return;
    const t = ctx.currentTime;
    [0, 4, 7, 12, 16, 19, 24].forEach((s, i) => tone(hz(s), t + i * 0.11, 0.5, 'triangle', 0.09));
  },
};
