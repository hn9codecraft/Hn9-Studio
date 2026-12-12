import assert from 'node:assert/strict';
import test from 'node:test';
import { budgetBadgeText, budgetRemainingText } from './budgetFormat.js';

const usdBudget = {
  display_currency: 'INR',
  spent_total_usd: 0,
  spent_total_display: 0,
  budget: { amount: 4, currency: 'USD', amount_usd: 4, amount_display: 376 },
  remaining: { amount: 4, amount_usd: 4, currency: 'USD' },
};

test('a USD budget is not labelled in rupees', () => {
  assert.equal(budgetBadgeText(usdBudget), 'Spent $0.00 / $4.00 (₹0.00 / ₹376.00)');
  assert.equal(budgetRemainingText(usdBudget), 'Spent $0.00 · Remaining $4.00');
});

test('an INR budget keeps the rupee symbol', () => {
  const summary = {
    display_currency: 'INR',
    spent_total_usd: 1,
    spent_total_display: 94,
    budget: { amount: 400, currency: 'INR', amount_usd: 4.26, amount_display: 400 },
    remaining: { amount: 306, currency: 'INR' },
  };
  assert.equal(budgetBadgeText(summary), 'Spent ₹94.00 / ₹400.00');
  assert.equal(budgetRemainingText(summary), 'Spent ₹94.00 · Remaining ₹306.00');
});
