## Brute force protection and mobile clients

Cospend's public API (link shares, and the v1 API used by mobile clients like MoneyBuster and PayForMe) is protected by Nextcloud's brute force protection. Each wrong project token or wrong link password counts as a failed attempt. After a few failures within 30 minutes, the client IP is blocked for the corresponding action and gets "429 Too Many Requests" responses even with correct credentials. A mobile client may then show an error like "Can't find the server".

To find the affected IP and action, look for "Bruteforce attempt" and "IP address blocked" lines in the Nextcloud log, then unblock the IP:

    occ security:bruteforce:attempts <ip>
    occ security:bruteforce:reset <ip>

The block also clears itself after 30 minutes. Disabling brute force protection globally (`auth.bruteforce.protection.enabled`) is not recommended. PayForMe versions before 2.6.1 sent one request per keystroke while typing the project password and could self-trigger the block, so keep your mobile clients up to date.

## Public project creation

There is an admin setting, in extra settings section, to enable public project creation. If this is enabled, anyone can create a project through the API (with MoneyBuster for example).
