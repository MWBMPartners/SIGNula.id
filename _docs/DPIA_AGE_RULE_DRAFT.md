# Data protection impact assessment: the age rule (DRAFT)

**Status: draft, written from the code on 25 December 2026. Nobody with legal
training has read it. It is not finished until the items under "For a lawyer"
are settled and somebody accountable signs it.** The rule is switched off
(`compliance.age_gate.enabled`). Issue #170.

**Data controller: [not decided].** The parent page and the legal templates name
the company from the site's settings or "MWBMPartners". Which legal body is the
controller, its address, its data protection contact and whether it needs a
representative in the EU or UK are all open.

## 1. What is being done, and why

SIGNula is a sign-in service that other websites and apps use. It now has
children's data rules to meet (for example UK GDPR article 8 and the UK
children's code, and EU GDPR article 8). The rule: nobody under 13; a parent's
approval below the age at which a person can agree for themselves where they
live; less data passed on for under-18s.

## 2. What is processed

| Data | Kept? |
|---|---|
| Date of birth, country | Used for one request, not stored. A test checks the database, sessions and logs for the dates it typed in |
| Age state (adult, child, waiting, refused, withdrawn) | On the account |
| 31 December of the year the person turns 18, and of the year they can agree for themselves | On under-18 accounts and approval records. **They show the year of birth** |
| Parent's e-mail address | Encrypted, with a keyed one-way fingerprint |
| Parent's link and the child's code | Fingerprints only |
| Parent's choices and times (approved, withdrawn, other companies' apps) | On the approval record |
| Request counts | Against a scrambled form of the browser and network address |
| Under-13 refusal | A signed cookie in the browser for 24 hours; nothing on the server |
| Messages to parents | In the e-mail queue until shortly after sending, at most 7 days if they cannot be sent |

Recipients: the e-mail provider (parent's address), and the websites and apps a
person signs in to (an identifier, and, as each is set up, name and e-mail).

## 3. How long

| What | How long |
|---|---|
| Unanswered request to a parent | Lapses after 7 days, then deleted |
| Existing account waiting for a parent | Deleted after 30 days |
| Approval taken back | 14 days to undo, then closed; deleted 30 days later |
| Closed as under age (by the check or an administrator) | Deleted after 30 days (a deletion the person asked for keeps its date) |
| Approval record | Until the child is old enough, or the account is deleted |
| "Never e-mail me again" fingerprint | 5 years |

**Every one of these depends on scheduled jobs** (`_docs/setup/SECURITY_SETUP.md`).
If they do not run, nothing is deleted although people are told it will be.

## 4. Is it necessary and in proportion

- The age question is neutral and asked before anything else, so it collects no
  other data from somebody who is refused.
- Nothing stronger than a declared age is used: no identity documents, no face
  estimation, no payment card check. This collects less, and is easy to get past.
- Approval by e-mail is a weak check of parenthood (see risk 1). Whether it is a
  "reasonable effort" for this service and its risks is for a lawyer.

## 5. Risks

| # | Risk | What is done | What remains |
|---|---|---|---|
| 1 | A child approves themselves with a second address of their own | Their own address is refused, including the usual variations of one mailbox; limits per address, browser and network | **It cannot be fully prevented.** A child with two addresses can do it |
| 2 | A child gives a false age | Question does not say what answer is needed; a refusal holds that browser for 24 hours; a super admin can close an account as under age | Clearing cookies or using another browser gets round it. Nothing checks an adult's answer |
| 3 | A child gives a false country | None | Country is whatever they choose |
| 4 | A surname reaches apps anyway | Surname and photo withheld for under-18s | An e-mail address, username or first-name box may contain it. SAML services that use the e-mail address as the name identifier receive it |
| 5 | Other companies' apps get a child's data | Off until a parent allows them | Applies only to children who need a parent. A 13 to 17 year old who can agree for themselves can use them |
| 6 | An app keeps working after approval is withdrawn or the account is closed | Sessions, refresh tokens and app sign-ins are ended and apps are told | An app that checks an access token by itself accepts it until it expires; SAML sessions already open at a service are not ended when a parent only stops other companies' apps |
| 7 | A parent's link leaks | Page sends no referrer and loads nothing from elsewhere; links are stored as fingerprints | **The web server's access log records the link.** Keep those logs private and short |
| 8 | Organisation administrators see a child's name and photo | None | Their member pages show them |
| 9 | A person is closed wrongly | Told by e-mail how to have it put right; 30 days before deletion | Putting it right is a manual database change; there is no button, and nothing checks who is writing beyond the e-mail address |
| 10 | A parent's address is used to pester | Limits; "never e-mail me again" | Up to the limits, anybody can cause a message to be sent |
| 11 | Data held about a child nobody has asked | They are treated as a child for what apps are told | Accounts that never sign in again are never asked |

## 6. Assumed (change the settings if wrong)

- Under 13 is refused everywhere.
- The age for agreeing for oneself is the list in `auth/AgeRule.php` (and the
  setting `compliance.age_gate.country_ages`). EU/EEA countries not listed count
  as 16; other countries not listed count as 13 (the owner's decision).
- **The country figures outside the UK and EU came from search summaries.**
  Canada applies Quebec's figure everywhere; India's and Sri Lanka's start in
  2027 and are applied early.
- A parent's approval is needed once, not per app; the parent can allow or stop
  other companies' apps.

## 7. For a lawyer

1. Who the controller is, and everything that follows (privacy notice, ICO
   registration, representative).
2. The lawful basis for each use, and whether approval by e-mail is enough,
   including under COPPA if people in the United States are let in (nothing
   treats them differently).
3. Every country figure, and whether any country needs more than an age.
4. Whether keeping two year-end dates, and the retention periods, are justified.
5. The Terms: whether a child can accept them, or the parent must, and the
   wording added about that. The Terms and Privacy pages are still templates.
6. Whether the UK children's code applies and, if so, the standards not met
   here (for example high privacy by default beyond the items above, profiling,
   geolocation, child-readable notices).
7. Whether other organisations on the service are joint controllers or
   processors for under-18s.

## 8. Before the switch goes on

- This document finished and signed.
- Scheduled jobs running; migrations up to 070 run.
- Each OAuth app and SAML service checked: marked as yours or not, and which
  details it is given.
- The legal pages shown to load in full on the live site.
- Not tested so far: PHP 8.4, DreamHost/Apache, a real browser, real e-mail or
  sign-in providers. What the payment providers are sent has not been checked.
