// Pure game logic (no DOM, no network). Mirrors api/lib/game.php.
// Board: flat array, 0 = blank. A move names the cell to slide the blank to; it must share the blank's row or column.
export const solved = n => Array.from({ length: n * n }, (_, i) => (i + 1) % (n * n));
export const isSolved = (b, n) => b.every((v, i) => v === (i + 1) % (n * n));

/** Returns the new board, or null if the move is illegal (the caller's board is never touched). */
export function applyMove(b, n, t) {
  const z = b.indexOf(0);
  if (!Number.isInteger(t) || t === z || t < 0 || t >= n * n) return null;
  const zr = (z / n) | 0, zc = z % n, tr = (t / n) | 0, tc = t % n;
  let step;
  if (zr === tr) step = tc > zc ? 1 : -1;
  else if (zc === tc) step = tr > zr ? n : -n;
  else return null;
  const c = b.slice();
  for (let i = z; i !== t; i += step) c[i] = c[i + step];
  c[t] = 0;
  return c;
}

/** Cells whose tile can move right now: everything in the blank's row or column. */
export function movable(b, n) {
  const z = b.indexOf(0), r = (z / n) | 0, c = z % n, out = [];
  for (let i = 0; i < n * n; i++) if (i !== z && (((i / n) | 0) === r || i % n === c)) out.push(i);
  return out;
}

/** Practice-only shuffle: random legal slides from the solved board, so it is always solvable. */
export function shuffleLocal(n) {
  let b = solved(n), prev = -1;
  for (let k = 0; k < n * n * 4 || isSolved(b, n); k++) {
    const z = b.indexOf(0), r = (z / n) | 0, c = z % n, o = [];
    if (r > 0) o.push(z - n); if (r < n - 1) o.push(z + n); if (c > 0) o.push(z - 1); if (c < n - 1) o.push(z + 1);
    const pick = o.filter(x => x !== prev);
    const t = pick[Math.floor(Math.random() * pick.length)];
    prev = z; b = applyMove(b, n, t);
  }
  return b;
}
