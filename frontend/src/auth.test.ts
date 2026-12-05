import { afterEach, describe, expect, it, vi } from 'vitest';
import { captureLoginLocation, LocationCaptureError } from './auth';

function position(accuracy = 12): GeolocationPosition {
  return {
    coords: { latitude: 12.9, longitude: 77.6, accuracy, altitude: null, altitudeAccuracy: null, heading: null, speed: null, toJSON: () => ({}) },
    timestamp: Date.parse('2026-12-04T10:00:00Z'), toJSON: () => ({}),
  } as GeolocationPosition;
}

function source(onWatch: (success: PositionCallback, error: PositionErrorCallback | null | undefined, options: PositionOptions | undefined) => void): Geolocation {
  const clearWatch = vi.fn();
  return {
    watchPosition(success, error, options) {
      expect(options).toMatchObject({ enableHighAccuracy: true, maximumAge: 0, timeout: 15_000 });
      onWatch(success, error, options);
      return 1;
    },
    getCurrentPosition: vi.fn(),
    clearWatch,
  };
}

describe('browser login location capture', () => {
  afterEach(() => vi.useRealTimers());

  it('returns a valid fresh fix when the browser reaches the server accuracy target', async () => {
    const geo = source((success) => success(position()));
    await expect(captureLoginLocation(geo)).resolves.toEqual({
      latitude: 12.9, longitude: 77.6, accuracy_meters: 12, captured_at: '2026-12-04T10:00:00.000Z',
    });
    expect(geo.clearWatch).toHaveBeenCalledWith(1);
  });

  it('keeps watching after a coarse fix and uses a later accurate fix', async () => {
    let update: PositionCallback | undefined;
    const capture = captureLoginLocation(source((success) => {
      update = success;
      success(position(240));
    }));
    update?.(position(42));
    await expect(capture).resolves.toMatchObject({ accuracy_meters: 42 });
  });

  it('fails closed with the measured accuracy when no precise fix arrives', async () => {
    vi.useFakeTimers();
    const capture = captureLoginLocation(source((success) => success(position(245))));
    const result = expect(capture).rejects.toMatchObject({ reason: 'inaccurate', accuracyMeters: 245, constructor: LocationCaptureError });
    await vi.advanceTimersByTimeAsync(15_000);
    await result;
  });

  it('reports browser permission denial immediately', async () => {
    await expect(captureLoginLocation(source((_success, error) => error?.({
      code: 1, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, message: 'denied',
    } as GeolocationPositionError)))).rejects.toMatchObject({ reason: 'denied', constructor: LocationCaptureError });
  });

  it('rejects invalid coordinates and handles browsers without geolocation', async () => {
    vi.useFakeTimers();
    const capture = captureLoginLocation(source((success) => success({
      ...position(), coords: { ...position().coords, latitude: 99 },
    } as GeolocationPosition)));
    const invalid = expect(capture).rejects.toMatchObject({ reason: 'invalid' });
    await vi.advanceTimersByTimeAsync(15_000);
    await invalid;
    await expect(captureLoginLocation(undefined)).rejects.toMatchObject({ reason: 'unsupported' });
  });
});
