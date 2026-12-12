const inr = new Intl.NumberFormat('en-IN', {
  style: 'currency',
  currency: 'INR',
  maximumFractionDigits: 2,
});

const usd = new Intl.NumberFormat('en-US', {
  style: 'currency',
  currency: 'USD',
  maximumFractionDigits: 2,
});

export function formatInr(value) {
  if (value == null || value === '' || Number.isNaN(Number(value))) {
    return '—';
  }

  return inr.format(Number(value));
}

export function formatUsd(value) {
  if (value == null || value === '' || Number.isNaN(Number(value))) {
    return '—';
  }

  return usd.format(Number(value));
}

export function notPriced(value) {
  if (value == null || value === '') {
    return '—';
  }

  return formatUsd(value);
}

export function istDayLabel(day) {
  if (!day || !/^\d{4}-\d{2}-\d{2}$/.test(day)) {
    return '—';
  }
  const [year, month, date] = day.split('-').map(Number);
  const stamp = new Date(Date.UTC(year, month - 1, date));

  return new Intl.DateTimeFormat('en-IN', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
  }).format(stamp);
}

export function sourceLabel(source) {
  if (source === 'edited') return 'Edited';
  if (source === 'env') return 'Set in .env';

  return 'Default';
}

const COUNT = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 });

export function formatCount(value) {
  const number = Number(value);
  if (!Number.isFinite(number)) return '0';

  return COUNT.format(number);
}

export function formatTokens(value) {
  if (value == null || value === '') return 'n/a';
  const number = Number(value);
  if (!Number.isFinite(number)) return 'n/a';

  return COUNT.format(number);
}

export function formatCompact(value) {
  if (value == null || value === '') return 'n/a';
  const number = Number(value);
  if (!Number.isFinite(number)) return 'n/a';
  const abs = Math.abs(number);
  if (abs < 1000) return COUNT.format(abs);
  const [divisor, suffix] = abs < 1_000_000 ? [1000, 'k'] : [1_000_000, 'M'];
  const scaled = abs / divisor;
  const text = scaled >= 100 ? scaled.toFixed(0) : scaled.toFixed(1).replace(/\.0$/, '');

  return text + suffix;
}

export function formatDuration(ms) {
  if (ms == null || ms === '') return 'n/a';
  const number = Number(ms);
  if (!Number.isFinite(number)) return 'n/a';
  if (number < 1000) return `${Math.round(number)} ms`;

  return `${(number / 1000).toFixed(1)} s`;
}

export function chipText(label, tokens, amount) {
  if (amount != null && amount !== '') return `${label} ${formatInr(amount)}`;
  if (tokens != null) return `${label} ${formatCompact(tokens)}`;

  return `${label} n/a`;
}

export function defaultRange(now = new Date()) {
  const today = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Kolkata',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(now);
  const end = new Date(`${today}T00:00:00Z`);
  const start = new Date(end);
  start.setUTCDate(start.getUTCDate() - 29);

  return { from: start.toISOString().slice(0, 10), to: today };
}

export function formatUpdated(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const text = date.toLocaleString('en-IN', {
    timeZone: 'Asia/Kolkata',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    hour12: true,
  });

  return `Last Updated ${text} IST`;
}
