import { apiRequest } from './apiClient';

export function getUsage(filters = {}) {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') {
      params.set(key, String(value));
    }
  });
  const query = params.toString();

  return apiRequest(`/ai-usage${query ? `?${query}` : ''}`);
}

export function saveUsagePrices(payload) {
  return apiRequest('/ai-usage/prices', {
    method: 'PUT',
    body: payload,
  });
}
