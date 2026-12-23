import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { JsonField } from './fields';

describe('JsonField', () => {
  it('reports invalid JSON, so the editor can block saving, and valid JSON once fixed', async () => {
    const onChange = vi.fn();
    const onValidityChange = vi.fn();
    const user = userEvent.setup();
    render(<JsonField label="Condition (JSON)" value={undefined} onChange={onChange} onValidityChange={onValidityChange} />);

    await user.click(screen.getByLabelText('Condition (JSON)'));
    await user.paste('{"field": "wsa"');

    expect(screen.getByText('This is not valid JSON.')).toBeDefined();
    expect(onValidityChange).toHaveBeenLastCalledWith(false);

    await user.paste(', "operator": "exists"}');

    expect(screen.queryByText('This is not valid JSON.')).toBeNull();
    expect(onValidityChange).toHaveBeenLastCalledWith(true);
    expect(onChange).toHaveBeenLastCalledWith({ field: 'wsa', operator: 'exists' });
  });
});
