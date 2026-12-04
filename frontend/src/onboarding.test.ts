import { afterEach, describe, expect, it, vi } from 'vitest';
import { buildEmploymentClassification, onboardingDashboardAllowed, policyContentPath, unwrapPage } from './onboarding';

afterEach(() => vi.unstubAllGlobals());

describe('candidate onboarding contracts', () => {
  it('sends no stale experience values for a fresher', () => {
    expect(buildEmploymentClassification({ employment_category: 'fresher', declared_experience_years: '8', previous_employer_count: '2' }))
      .toEqual({ employment_category: 'fresher' });
  });

  it('validates experienced candidates and accepts valid zero-year month totals', () => {
    expect(buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '0', declared_experience_months: '4', previous_employer_count: '1' }))
      .toEqual({ employment_category: 'experienced', declared_experience_years: 0, declared_experience_months: 4, previous_employer_count: 1 });
    expect(() => buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '0', declared_experience_months: '0', previous_employer_count: '1' })).toThrow();
    expect(() => buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '2', declared_experience_months: '12', previous_employer_count: '1' })).toThrow();
  });

  it('fails closed for dashboard access until backend approval', () => {
    expect(onboardingDashboardAllowed('approved')).toBe(true);
    expect(onboardingDashboardAllowed('not_required')).toBe(true);
    for (const stage of ['password_setup', 'profile_pending', 'policies_pending', 'orientation_pending', 'ready_for_review', 'hr_review', 'rejected', 'unknown']) {
      expect(onboardingDashboardAllowed(stage)).toBe(false);
    }
  });

  it('unwraps a backend pagination envelope without inventing rows', () => {
    expect(unwrapPage<{ id: number }>({ data: [{ id: 8 }], meta: { total: 1 } })).toEqual({ data: [{ id: 8 }], meta: { total: 1 } });
    expect(unwrapPage({ error: 'unavailable' })).toEqual({ data: [] });
  });

  it('converts only the approved policy endpoint into the same-origin proxy path', () => {
    vi.stubGlobal('window', { location: { origin: 'http://127.0.0.1:5173' } });
    expect(policyContentPath('http://127.0.0.1:8000/api/v1/onboarding/policies/9/content')).toBe('/api/v1/onboarding/policies/9/content');
    expect(policyContentPath('https://attacker.invalid/api/v1/onboarding/policies/9/content')).toBeNull();
    expect(policyContentPath('javascript:alert(1)')).toBeNull();
  });
});
