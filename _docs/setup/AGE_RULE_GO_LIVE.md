# Turning the age rule on (#170): checklist

The rule is off until a SIGNula global administrator turns it on at
**Admin → Age rule** (`/admin/age-rule`). Installing or updating never turns it on.

## Before

1. **Back up the whole database** and check you can restore it.
2. **Upload the new code, then run the database updates** (064 onwards) on
   `/admin/database-updates`. Note: 069 drops all e-mail that is waiting to be sent.
3. **Set up a mail provider** (`email.*` settings) and check a test message
   arrives. Check `url.base` is this site's address: parents' links start with it.
4. **Schedule the jobs** and let each run once:

   | Job | How often |
   |---|---|
   | `php web/_scripts/process_email_queue.php` | every 5 minutes |
   | `php web/public_html/cron/maintenance.php` | hourly |
   | `https://…/cron/compliance.php?token=…` (set `compliance.cron.secret_token`) | hourly. **Without it no account is ever deleted**, though people are told a date |
   | `php web/public_html/cron/logout-delivery.php` | every 5 minutes (tells apps to sign closed accounts out; the page below does not check this one) |

5. **Mark your own apps.** `/admin/oauth-clients`: tick "first-party" only for
   your apps. Anything unticked is treated as another company's.
6. **Check SAML services** (no admin page): what each is sent, and whether it is
   yours.
   `SELECT spID, displayName, attributeMap, requireConsent, isFirstParty, isActive FROM tblSAMLServiceProviders;`
7. **Have a lawyer check**: the age per country, the Terms and Privacy wording,
   who the data controller is, and the impact assessment
   (`_docs/DPIA_AGE_RULE_DRAFT.md`). None of this has been legally checked.

## Turning it on

Open `/admin/age-rule`. Fix everything marked **Must be fixed**, look at each
**Check yourself** point, tick the box and press the button. The page cannot tell
whether mail arrives or whether an app is marked correctly.

You will be asked your own date of birth on your next page. Every existing
account is asked once.

Then try it: sign up as an adult, and as a 14 year old in Germany with a parent's
address you can read.

## Turning it off

The same page. If you cannot get to it, run
`UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'compliance.age_gate.enabled';`

What **stays** after turning it off:

- Answers already given (adult, child, waiting, withdrawn, refused).
- **Deletion dates already set by the rule. Those accounts are still deleted**
  when the date comes. To keep the ones still waiting for a parent:

  ```sql
  UPDATE tblUsers SET deletionRequestedAt = NULL, deletionScheduledFor = NULL,
         deletionReason = NULL, ageDeadline = NULL
  WHERE BINARY deletionReason = 'age_rule' AND ageStatus = 'waiting_parent' AND deletedAt IS NULL;
  ```

  For an account closed as under age, see "Close: under age" in
  `SECURITY_SETUP.md`.
- Parents' records, until the hourly job clears them as usual.
