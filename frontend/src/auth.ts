import { ApiError, type AuthenticationResponse, type LoginLocation } from './api';

type SignInRequest = (identity: string, password: string, location?: LoginLocation) => Promise<AuthenticationResponse>;

export type LocationFailure = 'unsupported' | 'denied' | 'unavailable' | 'timeout' | 'invalid' | 'inaccurate';

export class LocationCaptureError extends Error {
  constructor(public readonly reason: LocationFailure, public readonly accuracyMeters?: number) {
    super('Location could not be captured.');
  }
}

type GeolocationSource = Pick<Geolocation, 'watchPosition' | 'clearWatch'>;

// This is only a client-side capture target. The server remains authoritative for policy.
const LOGIN_LOCATION_ACCURACY_TARGET_METERS = 100;
const LOGIN_LOCATION_CAPTURE_TIMEOUT_MS = 15_000;

export async function signInWithLocationFallback(
  identity: string,
  password: string,
  authenticate: SignInRequest,
  locate: () => Promise<LoginLocation>,
  onLocationRequired?: () => void,
): Promise<AuthenticationResponse> {
  try {
    return await authenticate(identity, password);
  } catch (failure) {
    if (!(failure instanceof ApiError) || failure.code !== 'location_required') throw failure;

    onLocationRequired?.();
    return authenticate(identity, password, await locate());
  }
}

export function captureLoginLocation(source?: GeolocationSource): Promise<LoginLocation> {
  const geolocation = source ?? (typeof navigator === 'undefined' ? undefined : navigator.geolocation);
  if (!geolocation) return Promise.reject(new LocationCaptureError('unsupported'));

  return new Promise((resolve, reject) => {
    let completed = false;
    let watchId: number | undefined;
    let clearWhenStarted = false;
    let best: LoginLocation | undefined;
    let lastFailure: LocationFailure | undefined;
    const finish = (result?: LoginLocation, failure?: LocationFailure) => {
      if (completed) return;
      completed = true;
      clearTimeout(timeoutId);
      if (watchId === undefined) clearWhenStarted = true;
      else geolocation.clearWatch(watchId);

      if (result) resolve(result);
      else reject(new LocationCaptureError(failure ?? 'unavailable', best?.accuracy_meters));
    };

    const onPosition = (position: GeolocationPosition) => {
      const { latitude, longitude, accuracy } = position.coords;
      const captured = new Date(position.timestamp);
      if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
        || !Number.isFinite(longitude) || longitude < -180 || longitude > 180
        || !Number.isFinite(accuracy) || accuracy <= 0 || Number.isNaN(captured.getTime())) {
        lastFailure = 'invalid';
        return;
      }

      const candidate = { latitude, longitude, accuracy_meters: accuracy, captured_at: captured.toISOString() };
      if (!best || accuracy < best.accuracy_meters) best = candidate;
      if (accuracy <= LOGIN_LOCATION_ACCURACY_TARGET_METERS) finish(candidate);
    };

    const onError = (error: GeolocationPositionError) => {
      const reason: LocationFailure = error.code === error.PERMISSION_DENIED ? 'denied'
        : error.code === error.POSITION_UNAVAILABLE ? 'unavailable' : 'timeout';
      lastFailure = reason;
      if (reason === 'denied') finish(undefined, reason);
    };

    const timeoutId = setTimeout(() => {
      if (best) finish(undefined, 'inaccurate');
      else finish(undefined, lastFailure ?? 'timeout');
    }, LOGIN_LOCATION_CAPTURE_TIMEOUT_MS);

    try {
      watchId = geolocation.watchPosition(onPosition, onError, {
        enableHighAccuracy: true,
        timeout: LOGIN_LOCATION_CAPTURE_TIMEOUT_MS,
        maximumAge: 0,
      });
      if (clearWhenStarted) geolocation.clearWatch(watchId);
    } catch {
      finish(undefined, 'unavailable');
    }
  });
}
