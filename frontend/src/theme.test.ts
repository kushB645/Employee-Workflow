import { describe, expect, it, vi } from 'vitest';
import { backgrounds, defaultTheme, glass, loadTheme, saveTheme, validTheme } from './theme';

describe('workspace theme', () => {
  it('preserves the reference palette combinations', () => {
    expect(backgrounds).toHaveLength(6);
    expect(glass).toHaveLength(7);
    expect(backgrounds.length * glass.length).toBe(42);
  });

  it('rejects tampered or unsupported stored values', () => {
    expect(validTheme({ background: -1, glass: 0 })).toBe(false);
    expect(validTheme({ background: 0, glass: 7 })).toBe(false);
    expect(validTheme({ background: '1', glass: 1 })).toBe(false);
  });

  it('recovers safely when browser storage is unavailable', () => {
    vi.stubGlobal('localStorage', { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } });
    expect(loadTheme()).toEqual(defaultTheme);
    expect(() => saveTheme(defaultTheme)).not.toThrow();
    vi.unstubAllGlobals();
  });
});
