import { describe, expect, it, vi } from 'vitest';
import { captureLoginLocation, LocationCaptureError } from './auth';

function source(position?: Partial<GeolocationPosition>, failure?: number): Geolocation {
  return {
    getCurrentPosition(success, error, options) {
      expect(options).toMatchObject({ enableHighAccuracy: true, maximumAge: 0 });
      if (failure !== undefined) {
        error?.({ code: failure, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, message: 'test' } as GeolocationPositionError);
        return;
      }
      success({
        coords: { latitude: 12.9, longitude: 77.6, accuracy: 12, altitude: null, altitudeAccuracy: null, heading: null, speed: null, toJSON: () => ({}) },
        timestamp: Date.parse('2026-12-04T10:00:00Z'), toJSON: () => ({}), ...position,
      } as GeolocationPosition);
    },
    watchPosition: vi.fn(), clearWatch: vi.fn(),
  };
}

describe('browser login location capture', () => {
  it('returns finite coordinates with a fresh ISO timestamp for server verification', async () => {
    await expect(captureLoginLocation(source())).resolves.toEqual({
      latitude: 12.9, longitude: 77.6, accuracy_meters: 12, captured_at: '2026-12-04T10:00:00.000Z',
    });
  });

  it.each([[1, 'denied'], [2, 'unavailable'], [3, 'timeout']] as const)(
    'reports geolocation failure %s without creating an exemption', async (code, reason) => {
      await expect(captureLoginLocation(source(undefined, code))).rejects.toMatchObject({
        reason, constructor: LocationCaptureError,
      });
    },
  );

  it('rejects invalid coordinates and handles browsers without geolocation', async () => {
    await expect(captureLoginLocation(source({ coords: { latitude: 99 } as GeolocationCoordinates }))).rejects.toMatchObject({ reason: 'invalid' });
    await expect(captureLoginLocation(undefined)).rejects.toMatchObject({ reason: 'unsupported' });
  });
});
