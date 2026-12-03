Set up your EEV Workforce account

Your employee ID is {{ $employeeNumber }}.

Use this secure link to create your password:
{{ $invitationUrl }}

This one-time link expires at {{ $expiresAt->setTimezone(config('app.timezone'))->toDayDateTimeString() }}.
For your security, do not share this link. EEV will never email you a password.
