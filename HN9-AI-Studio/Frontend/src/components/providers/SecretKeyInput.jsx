import { useState } from 'react';

/**
 * A key field Chrome will not treat as the account password.
 * The control stays read-only until focus, and a value the user did not type is ignored.
 */
export default function SecretKeyInput({ id, value, onUserChange, disabled = false, placeholder = '' }) {
  const [reveal, setReveal] = useState(false);
  const [armed, setArmed] = useState(false);

  function onChange(event) {
    if (!armed) {
      event.target.value = value || '';
      return;
    }
    const inputType = event.nativeEvent?.inputType ?? '';
    const typed = (inputType.startsWith('insert') || inputType.startsWith('delete') || inputType === 'historyUndo' || inputType === 'historyRedo')
      && inputType !== 'insertReplacementText';
    if (!typed) {
      event.target.value = value || '';
      return;
    }
    onUserChange(event.target.value);
  }

  return (
    <div className="secret-key">
      <input
        id={id}
        name={id}
        className={`form-control secret-key__input${reveal ? ' is-visible' : ''}`}
        type="text"
        inputMode="text"
        value={value}
        disabled={disabled}
        placeholder={placeholder}
        autoComplete="off"
        autoCorrect="off"
        autoCapitalize="none"
        spellCheck={false}
        data-1p-ignore="true"
        data-lpignore="true"
        data-form-type="other"
        readOnly={!armed || disabled}
        onFocus={() => {
          if (!disabled) setArmed(true);
        }}
        onChange={onChange}
      />
      <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => setReveal((open) => !open)} disabled={disabled}>
        {reveal ? 'Hide' : 'Show'}
      </button>
    </div>
  );
}
