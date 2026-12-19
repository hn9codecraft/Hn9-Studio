export function currencySymbol(currency) {
  return String(currency || '').toUpperCase() === 'INR' ? '₹' : '$';
}

export function formatMoney(amount, currency) {
  const value = Number(amount);
  const safe = Number.isFinite(value) ? value : 0;

  return `${currencySymbol(currency)}${safe.toFixed(2)}`;
}

function spentInBudgetCurrency(summary, currency) {
  if (currency === 'INR' && summary?.display_currency === 'INR') {
    return summary.spent_total_display;
  }

  return summary?.spent_total_usd;
}

/** Header badge. The symbol matches the budget currency, not the display currency. */
export function budgetBadgeText(summary) {
  const budget = summary?.budget;
  if (!budget || budget.amount == null) {
    return 'No budget set';
  }
  const currency = String(budget.currency || 'USD').toUpperCase();
  const text = `Spent ${formatMoney(spentInBudgetCurrency(summary, currency), currency)} / ${formatMoney(budget.amount, currency)}`;
  if (currency !== 'INR' && summary?.display_currency === 'INR' && budget.amount_display != null) {
    return `${text} (${formatMoney(summary.spent_total_display, 'INR')} / ${formatMoney(budget.amount_display, 'INR')})`;
  }

  return text;
}

/** Quick start line. Remaining uses the budget currency, same as the badge. */
export function budgetRemainingText(summary) {
  const budget = summary?.budget;
  const currency = String(budget?.currency || 'USD').toUpperCase();
  const spent = formatMoney(spentInBudgetCurrency(summary, currency), currency);
  const remaining = summary?.remaining;
  if (!budget || remaining?.amount == null) {
    return `Spent ${spent} · No budget set`;
  }
  const remainingCurrency = String(remaining.currency || currency).toUpperCase();

  return `Spent ${spent} · Remaining ${formatMoney(remaining.amount, remainingCurrency)}`;
}
