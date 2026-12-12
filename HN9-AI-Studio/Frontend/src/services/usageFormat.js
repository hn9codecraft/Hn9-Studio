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
