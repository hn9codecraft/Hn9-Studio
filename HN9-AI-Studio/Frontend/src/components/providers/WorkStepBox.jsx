import { useState } from 'react';
import { friendlyError } from '../../services/studioMessages';
import { deleteWorkStep, saveWorkStep } from '../../services/workStepService';
import { boxStatusLabel, fieldKeyError, gujaratiWarning, keyToSend, platformLabel } from '../../services/workStepForm';
import { BusyButton, StatusBadge } from '../studio/StudioUi';
import SecretKeyInput from './SecretKeyInput';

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
  const [keyTouched, setKeyTouched] = useState(false);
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
    const typed = keyToSend(apiKey, keyTouched);
    const problem = fieldKeyError(apiKey, { touched: keyTouched });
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
      if (typed !== '') payload.api_key = typed;
      if (showModel) payload.model = model.trim();
      if (box.needs_voice && voiceId.trim() !== '') payload.voice_id = voiceId.trim();
      if (box.step === 'voice_gu') payload.experimental = provider === 'xai';
      const saved = await saveWorkStep(box.step, payload);
      setApiKey('');
      setKeyTouched(false);
      setVoiceId('');
      setNote(saved?.saved?.message || 'Saved.');
      onChanged?.(saved);
    } catch (err) {
      const text = friendlyError(err, 'The key could not be saved.');
      const hint = typeof err?.context?.hint === 'string' ? err.context.hint.trim() : '';
      setError(hint !== '' && !text.includes(hint) ? `${text} ${hint}` : text);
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
        <span className="d-flex align-items-center gap-2">
          {box.assignment === 'auto' ? <span className="tag-amber">Current</span> : null}
          <StatusBadge tone={box.format_message && box.status === 'unreachable' ? 'danger' : (TONE[box.status] || 'neutral')}>{boxStatusLabel(box)}</StatusBadge>
        </span>
      </div>
      <p className="small text-secondary mb-2 mt-2">{box.description}</p>
      {box.format_message && box.status !== 'unreachable' ? <p className="small text-danger mb-2">{box.format_message}</p> : null}
      {box.key_hint ? <p className="small text-danger mb-2">{box.key_hint}</p> : null}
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

      <label className="form-label" htmlFor={`ai-key-${box.step}`}>
        API key
      </label>
      <SecretKeyInput
        id={`ai-key-${box.step}`}
        value={apiKey}
        disabled={locked}
        placeholder={locked ? 'Key from .env' : 'Paste a new key, or leave blank to reuse'}
        onUserChange={(next) => {
          setKeyTouched(true);
          setApiKey(next);
          setError(fieldKeyError(next, { touched: true }));
        }}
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
        <button type="button" className="btn btn-outline-danger btn-sm" onClick={remove} disabled={busy !== '' || box.assignment !== 'saved'}>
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
