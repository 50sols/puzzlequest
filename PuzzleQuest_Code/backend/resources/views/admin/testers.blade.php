<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>PuzzleQuest — Ad-Free QA Testers</title>
<style>
body{font:15px system-ui,sans-serif;max-width:1080px;margin:2rem auto;padding:0 1rem;color:#20212b}
table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{text-align:left;border-bottom:1px solid #ddd;padding:.65rem}
input,button{padding:.65rem;margin:.2rem}code{font-size:13px}
aside{padding:1rem;background:#f5f1e4}form{display:inline-block}
</style></head><body>
<p><a href="/admin">← Admin Dashboard</a></p>
<h1>Friends Beta Testers — Ad-Free QA</h1>
<aside>Tester accounts must not be served paid Google ads. The 7-day chest is earned from online gameplay and written feedback only. No rewarded-ad quotas, no cash entitlements, and no payouts are processed in this system.</aside>
@if(session('success'))<p role="status">{{session('success')}}</p>@endif
@if($errors->any())<p role="alert">{{$errors->first()}}</p>@endif
<h2>Invite registered player</h2>
<form action="/admin/testers/enroll" method="post">@csrf
<label>Player email <input type="email" name="email" required maxlength="254"></label>
<button type="submit">Enroll / Reactivate</button></form>
<p>Changes require an Owner session reauthenticated in the last 10 minutes.</p>
<h2>Testers (up to 100)</h2>
<table><thead><tr><th>Player</th><th>Email</th><th>Started (UTC)</th><th>State</th><th>Action</th></tr></thead>
<tbody>@forelse($testers as $t)
<tr><td>{{ $t->name }} (#{{ $t->user_id }})</td><td>{{ $t->email }}</td><td>{{ $t->start_date }}</td><td>{{ $t->state }}</td>
<td>@if($t->state==='active')<form action="/admin/testers/stop" method="post">@csrf
<input type="hidden" name="user_id" value="{{ $t->user_id }}"><button type="submit">Disable</button></form>@endif</td></tr>
@empty<tr><td colspan="5">No invited testers.</td></tr>@endforelse</tbody></table>
<h2>Completed QA chests (up to 100)</h2>
<table><thead><tr><th>Tester</th><th>Week</th><th>Code</th><th>Completed</th><th>Feedback</th></tr></thead>
<tbody>@forelse($claims as $c)
<tr><td>{{ $c->name }} ({{ $c->email }})</td><td>{{ $c->week_number }}</td><td><code>{{ $c->completion_code }}</code></td><td>{{ $c->completed_at }}</td><td>{{ $c->feedback }}</td></tr>
@empty<tr><td colspan="5">No completed chests.</td></tr>@endforelse</tbody></table>
</body></html>
