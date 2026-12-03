<!doctype html>
<html lang="en">
<body>
    <h1>Set up your EEV Workforce account</h1>
    <p>Your employee ID is <strong>{{ $employeeNumber }}</strong>.</p>
    <p>Use this secure link to create your password:</p>
    <p><a href="{{ $invitationUrl }}">Create your password</a></p>
    <p>This one-time link expires at {{ $expiresAt->setTimezone(config('app.timezone'))->toDayDateTimeString() }}.</p>
    <p>For your security, do not share this link. EEV will never email you a password.</p>
</body>
</html>
