import type { LoginLocation } from './api';

export type LocationFailure = 'unsupported' | 'denied' | 'unavailable' | 'timeout' | 'invalid';

export class LocationCaptureError extends Error {
  constructor(public readonly reason: LocationFailure) {
    super('Location could not be captured.');
  }
}

type GeolocationSource = Pick<Geolocation, 'getCurrentPosition'>;

export function captureLoginLocation(source?: GeolocationSource): Promise<LoginLocation> {
  const geolocation = source ?? (typeof navigator === 'undefined' ? undefined : navigator.geolocation);
  if (!geolocation) return Promise.reject(new LocationCaptureError('unsupported'));

  return new Promise((resolve, reject) => {
    geolocation.getCurrentPosition((position) => {
      const { latitude, longitude, accuracy } = position.coords;
      const captured = new Date(position.timestamp);
      if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
        || !Number.isFinite(longitude) || longitude < -180 || longitude > 180
        || !Number.isFinite(accuracy) || accuracy <= 0 || Number.isNaN(captured.getTime())) {
        reject(new LocationCaptureError('invalid'));
        return;
      }
      resolve({ latitude, longitude, accuracy_meters: accuracy, captured_at: captured.toISOString() });
    }, (error) => {
      const reason: LocationFailure = error.code === error.PERMISSION_DENIED ? 'denied'
        : error.code === error.POSITION_UNAVAILABLE ? 'unavailable' : 'timeout';
      reject(new LocationCaptureError(reason));
    }, { enableHighAccuracy: true, timeout: 15_000, maximumAge: 0 });
  });
}
