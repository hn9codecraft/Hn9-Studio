import { useState } from 'react';
import { friendlyError } from '../../services/studioMessages';
import { deleteWorkStep, saveWorkStep } from '../../services/workStepService';
import { gujaratiWarning, keyProblem, platformLabel, statusLabel } from '../../services/workStepForm';
import { BusyButton, StatusBadge } from '../studio/StudioUi';

const TONE = {
  none: 'neutral',
  connected: 'success',
  invalid_key: 'danger',
  unreachable: 'warning',
  rate_limited: 'warning',
  not_tested: 'progress',
  not_verifiable: 'neutral',
};

export default function WorkStepBox({ box, onChanged }) {
  const [provider, setProvider] = useState(box.provider_slug || '');
  const [apiKey, setApiKey] = useState('');
  const [model, setModel] = useState('');
  const [showModel, setShowModel] = useState(false);
  const [voiceId, setVoiceId] = useState('');
  const [removeKey, setRemoveKey] = useState(false);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [note, setNote] = useState('');
  const locked = box.env_override === true;
  const others = Array.isArray(box.used_by_steps) ? box.used_by_steps : [];
  const canDeleteKey = !locked && box.source === 'stored' && others.length === 0;
  const chosen = provider || box.provider_slug || '';
  const warning = gujaratiWarning(box.step, chosen);

  async function save() {
    const problem = keyProblem(apiKey);
    if (problem) {
      setError(problem);
      return;
    }
    setBusy('save');
    setError('');
    setNote('');
    try {
      const payload = {};
      if (provider) payload.provider = provider;
      if (apiKey.trim() !== '') payload.api_key = apiKey.trim();
      if (showModel) payload.model = model.trim();
      if (box.needs_voice && voiceId.trim() !== '') payload.voice_id = voiceId.trim();
      if (box.step === 'voice_gu') payload.experimental = provider === 'xai';
      const saved = await saveWorkStep(box.step, payload);
      setApiKey('');
      setVoiceId('');
      setNote(saved?.saved?.message || 'Saved.');
      onChanged?.(saved);
    } catch (err) {
      setError(friendlyError(err, 'The key could not be saved.'));
    } finally {
      setBusy('');
    }
  }

  async function remove() {
    const label = box.label || 'this box';
    if (!window.confirm(`Delete the choice for ${label}?`)) {
      return;
    }
    setBusy('delete');
    setError('');
    setNote('');
    try {
      const saved = await deleteWorkStep(box.step, removeKey && canDeleteKey);
      setProvider('');
      setRemoveKey(false);
      setNote(saved?.message || 'The choice was removed.');
      onChanged?.(saved);
    } catch (err) {
      setError(friendlyError(err, 'The choice could not be removed.'));
    } finally {
      setBusy('');
    }
  }

  return (
    <article className={`work-step-card work-step-card--${box.step}`} aria-labelledby={`work-${box.step}`}>
      <div className="d-flex flex-wrap justify-content-between gap-2">
        <h3 className="h6 mb-0" id={`work-${box.step}`}>
          {box.label}
        </h3>
        <StatusBadge tone={TONE[box.status] || 'neutral'}>{statusLabel(box.status)}</StatusBadge>
      </div>
      <p className="small text-secondary mb-2 mt-2">{box.description}</p>
      {box.masked ? <p className="small mb-2">{box.masked}</p> : null}
      {box.model ? (
        <p className="small mb-2">
          Model: {box.model}
          {box.model_auto ? ' (auto)' : ''}
        </p>
      ) : null}
      {box.model_required ? <p className="small mb-2">Type the model id from the provider.</p> : null}
      {others.length > 0 ? (
        <p className="small text-secondary mb-2">Also used by: {others.join(', ')}</p>
      ) : null}
      {locked ? <p className="small text-secondary mb-2">Key from .env. Delete removes only this choice.</p> : null}
      {warning ? <p className="small text-warning mb-2">{warning}</p> : null}
      {error ? <p className="small text-danger">{error}</p> : null}
      {note ? <p className="small text-success">{note}</p> : null}

      <label className="form-label" htmlFor={`platform-${box.step}`}>
        Platform
      </label>
      <select
        id={`platform-${box.step}`}
        className="form-select mb-2"
        value={provider}
        onChange={(event) => setProvider(event.target.value)}
      >
        <option value="">Auto-detect from key</option>
        {(box.allowed_providers || []).map((item) => (
          <option key={item.slug} value={item.slug}>
            {platformLabel(box.step, item.slug, item.label)}
          </option>
        ))}
      </select>

      <label className="form-label" htmlFor={`key-${box.step}`}>
        API key
      </label>
      <input
        id={`key-${box.step}`}
        className="form-control"
        type="password"
        autoComplete="new-password"
        value={apiKey}
        disabled={locked}
        placeholder={locked ? 'Key from .env' : 'Paste a new key, or leave blank to reuse'}
        onChange={(event) => setApiKey(event.target.value)}
      />

      {box.needs_voice ? (
        <div className="mt-2">
          <label className="form-label" htmlFor={`voice-${box.step}`}>
            Voice ID (optional)
          </label>
          <input
            id={`voice-${box.step}`}
            className="form-control"
            value={voiceId}
            autoComplete="off"
            placeholder={box.voice_id_set ? 'A voice id is already saved' : 'Leave blank to use the usual voice'}
            onChange={(event) => setVoiceId(event.target.value)}
          />
        </div>
      ) : null}

      <div className="mt-2">
        <button type="button" className="btn btn-link btn-sm px-0" onClick={() => setShowModel((open) => !open)}>
          Change model
        </button>
        {showModel ? (
          <input
            className="form-control form-control-sm"
            value={model}
            aria-label={`Model for ${box.label}`}
            placeholder="Model id"
            onChange={(event) => setModel(event.target.value)}
          />
        ) : null}
      </div>

      <div className="d-flex flex-wrap gap-2 mt-3">
        <BusyButton className="btn btn-primary btn-sm" busy={busy === 'save'} busyLabel="Saving and testing…" onClick={save}>
          Save
        </BusyButton>
        <button type="button" className="btn btn-outline-danger btn-sm" onClick={remove} disabled={busy !== '' || !box.provider_slug}>
          <i className="bi bi-trash" aria-hidden="true" /> Delete
        </button>
      </div>
      {canDeleteKey ? (
        <label className="form-check mt-2 small">
          <input
            className="form-check-input"
            type="checkbox"
            checked={removeKey}
            onChange={(event) => setRemoveKey(event.target.checked)}
          />
          <span className="form-check-label">Also delete the saved {box.provider_label || 'platform'} key</span>
        </label>
      ) : null}
    </article>
  );
}
