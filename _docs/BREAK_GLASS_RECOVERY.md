# Emergency access for global administrators

For when a SIGNula **global administrator** cannot sign in: forgotten password with
broken email, lost phone and passkeys, and so on. Organisation administrators have
no emergency route; a global administrator helps them.

**Avoid needing it:** keep at least two global administrators, each with passkeys
and recovery codes.

## Who can use it

Only someone who can add a file on the server (SFTP or the hosting panel's file
manager). No command line is needed.

## Steps

1. Open `https://your-domain/recover`.
2. Press **Put a new random code in the box** (or make 40 random letters and
   numbers with a password manager).
3. Make a plain text file called `break-glass.txt` in the `web/_private/` folder
   (next to `web/public_html`, not inside it) with these three lines:

   ```text
   email: the-admin@example.org
   code: the random code
   expires: 2026-01-31 14:20 UTC
   ```

   Copy the `expires` line from the page: it is 15 minutes from now, server time.
4. Back on the page (do not reload it, or the box changes), type the same code and
   a new password, then press **Recover the account**.
5. Sign in with the new password and set up your passkeys and authenticator again.

## What it does

- Sets the new password (normal password rules; old passwords cannot be reused).
- Clears the temporary lock after wrong passwords, and the "too many attempts"
  blocks on the address you recover from and on the account.
- **Removes** the authenticator app, email codes, backup codes, passkeys and linked
  Google, Microsoft and other sign-ins.
- Signs the account out everywhere, including apps.
- Marks the account's e-mail address as confirmed, so the "confirm your e-mail
  first" rule cannot keep you out. A changed address counts as unconfirmed, so if
  the address is wrong or you cannot receive mail there, turn the rule off (set
  `email_verification.allow_login_unverified` on) before changing it.
- Does **not** sign you in.
- Emails every global administrator and writes to the audit log.

## What it will not do

Create an account, make someone an administrator, or bring back a suspended,
locked-by-an-administrator or deleted account.

## If it succeeds but sign-in is still refused

Recovery does not lift an IP address block made by an administrator or by the IP
reputation check, and does not change CAPTCHA settings. Sign in from another
network, or fix that setting.

## If it says "Recovery was not carried out"

The message is the same for every reason, on purpose. Check:

- the file is at `web/_private/break-glass.txt` and has all three lines;
- the file was saved in the last 15 minutes and `expires` is in the next 15 minutes
  (some upload tools keep the old date from your computer: save it again just before
  uploading);
- the code typed matches the file, is at least 32 characters and has not been used;
- the email is that of an active global administrator.

After 10 tries from one address, wait 15 minutes. The server's PHP error log
(`web/_private/logs/php_errors.log`, or the host's log) records the actual reason.

## How it is protected (for maintainers)

- The file sits outside the web root. It must be fresh by modification time **and**
  by the `expires` line inside it, so an old, copied, redeployed or accidentally
  committed file is useless. `web/_private/break-glass*` is ignored by git.
- Codes: 32 to 200 characters, varied, not the example, compared in constant time.
- Single use: a hash of each used code is stored in `tblBreakGlassUsed`. The file is
  also deleted if the server allows, but nothing relies on that.
- The code is only read from a POST, with a form token. One message for every
  refusal, after at least 1.5 seconds.
- 10 attempts per address per 15 minutes, counted in a file. There is no limit
  across all addresses, so strangers cannot use it up and keep the real
  administrator out; a random 32-character code cannot be guessed.
- The page does not use the login session, session fingerprint, IP blocklist, bot
  rules or database rate limits.
- It still needs PHP, the database and the `_private` settings to work. If the
  database itself is lost, restore it from a backup.
