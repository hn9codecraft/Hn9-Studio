import { apiRequest } from './apiClient';

export function listWorkSteps() {
  return apiRequest('/ai-work-steps');
}

export function saveWorkStep(step, payload) {
  return apiRequest(`/ai-work-steps/${step}`, {
    method: 'PUT',
    body: payload,
  });
}

export function deleteWorkStep(step, removeKey = false) {
  const query = removeKey ? '?remove_key=1' : '';

  return apiRequest(`/ai-work-steps/${step}${query}`, {
    method: 'DELETE',
  });
}
