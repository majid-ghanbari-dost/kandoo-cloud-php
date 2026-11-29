# Q-REVIEW-PR79 — three ways an Iranian mobile number still reaches the log unredacted

PHP-B pair review of Kandoo PR #79 ("deterministic LAN tie-break + separator-tolerant phone PII
redaction"), head `319c282`. Read-only; that repo is not mine to edit (PM-32). Scope: the two phone
regexes in `src/Kandoo.App/Logic/StorePageDiagnostics.cs` only.

The change is a real improvement (separators, Persian/Arabic-Indic digits, a 4-hex-group lookbehind
so GUIDs are not eaten). Three gaps remain, in order of how likely they are in a Persian log file:

## 1. Directional marks as separators (most likely, costs the least to fix)

The separator class is `[ \t\u00A0\u2009\-–]`. Persian text routinely carries `U+200F` (RLM),
`U+200E` (LRM) and `U+200C` (ZWNJ) *inside* a number when it is copied from a right-to-left
document or a messaging app. `0912\u200F3456789` — thirteen characters that render as a normal
number — matches neither regex, because a directional mark is not in the class and is not a digit.

**Fix:** add `\u200c\u200e\u200f\u202a-\u202e\u2066-\u2069` to the separator class of both regexes
and add one test per mark. These characters can never be part of a real digit run, so the class
cannot start eating unrelated text.

## 2. `0098` + ten digits with no separator

`00989123456789` (the ITU form, common in printed material) is missed by both:
- the prefixed regex accepts `\+?(98|۹۸|٩٨)` or a leading `0` + `9`, not `00` + `98`;
- the bare-national regex needs a non-digit *before* the first `9`, and here that character is `8`.

The variant with spaces (`0098 912 345 6789`) **is** caught, because the bare regex starts at the
space — so the failure is narrower than it looks, but it is exactly the shape that survives a
copy-paste.

**Fix:** allow an optional `00` before the country code in the prefixed regex
(`(?:\+|00)?(?:98|۹۸|٩٨)`), or add `0{0,2}98` to the alternation.

## 3. `.` and `,` are not separators

`0912.345.6789` and `0912,345,6789` appear in CSV-ish exports and in text typed by people. The
separator class has spaces and dashes only. Whether to include them is a judgement call — a dot is
also the decimal separator, so a false positive would redact a price — but a phone-shaped
`9xx[.]xxx[.]xxxx` is not a price, and the existing `(?!\s*(?:ریال|تومان|…))` guard already handles
the common currency case.

## Not claimed

I did not run the C# tests; these are readings of the regexes against the shapes Persian phone
numbers take. I make no claim about the LAN tie-break half of PR #79.
