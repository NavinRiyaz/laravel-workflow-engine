import { useEffect, useId, useRef, useState } from 'react';

interface JsonFieldProps {
  label: string;
  value: unknown;
  /** Called with the parsed value, or undefined when the box is empty. */
  onChange: (value: unknown) => void;
  /** Reports whether the text can be saved; invalid JSON cannot be sent. */
  onValidityChange: (valid: boolean) => void;
}

/**
 * A JSON text box. It only checks that the text is JSON; the backend
 * checks what the JSON means.
 */
export function JsonField({ label, value, onChange, onValidityChange }: JsonFieldProps) {
  const id = useId();
  const [text, setText] = useState(() => (value === undefined ? '' : JSON.stringify(value, null, 2)));
  const [invalid, setInvalid] = useState(false);

  const reportValidity = useRef(onValidityChange);

  useEffect(() => {
    reportValidity.current = onValidityChange;
  });

  // An unmounted field no longer blocks saving.
  useEffect(() => () => reportValidity.current(true), []);

  function change(next: string): void {
    setText(next);

    if (next.trim() === '') {
      setInvalid(false);
      onValidityChange(true);
      onChange(undefined);

      return;
    }

    try {
      const parsed: unknown = JSON.parse(next);
      setInvalid(false);
      onValidityChange(true);
      onChange(parsed);
    } catch {
      setInvalid(true);
      onValidityChange(false);
    }
  }

  return (
    <div className="wfe-field">
      <label htmlFor={id}>{label}</label>
      <textarea
        id={id}
        rows={5}
        spellCheck={false}
        value={text}
        aria-invalid={invalid}
        onChange={(event) => change(event.target.value)}
      />
      {invalid && <p className="wfe-field-error">This is not valid JSON.</p>}
    </div>
  );
}

interface ListFieldProps {
  label: string;
  value: unknown;
  onChange: (value: string[]) => void;
}

/** A comma-separated list of words, such as human-task outcomes. */
export function ListField({ label, value, onChange }: ListFieldProps) {
  const id = useId();
  const [text, setText] = useState(() => (Array.isArray(value) ? value.join(', ') : ''));

  return (
    <div className="wfe-field">
      <label htmlFor={id}>{label}</label>
      <input
        id={id}
        value={text}
        onChange={(event) => {
          setText(event.target.value);
          onChange(event.target.value.split(',').map((item) => item.trim()).filter((item) => item !== ''));
        }}
      />
    </div>
  );
}

interface TextFieldProps {
  label: string;
  value: unknown;
  type?: 'text' | 'number';
  onChange: (value: string) => void;
}

export function TextField({ label, value, type = 'text', onChange }: TextFieldProps) {
  const id = useId();

  return (
    <div className="wfe-field">
      <label htmlFor={id}>{label}</label>
      <input
        id={id}
        type={type}
        value={typeof value === 'string' || typeof value === 'number' ? value : ''}
        onChange={(event) => onChange(event.target.value)}
      />
    </div>
  );
}

interface SelectFieldProps {
  label: string;
  value: string;
  options: Array<[value: string, label: string]>;
  onChange: (value: string) => void;
}

export function SelectField({ label, value, options, onChange }: SelectFieldProps) {
  const id = useId();

  return (
    <div className="wfe-field">
      <label htmlFor={id}>{label}</label>
      <select id={id} value={value} onChange={(event) => onChange(event.target.value)}>
        {options.map(([optionValue, optionLabel]) => (
          <option key={optionValue} value={optionValue}>
            {optionLabel}
          </option>
        ))}
      </select>
    </div>
  );
}

interface CheckboxFieldProps {
  label: string;
  checked: boolean;
  onChange: (checked: boolean) => void;
}

export function CheckboxField({ label, checked, onChange }: CheckboxFieldProps) {
  return (
    <label className="wfe-checkbox">
      <input type="checkbox" checked={checked} onChange={(event) => onChange(event.target.checked)} />
      {label}
    </label>
  );
}
