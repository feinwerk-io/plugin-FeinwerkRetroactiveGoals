# Feinwerk Retroactive Goals

Fill a goal with past conversions: preview which earlier visits already reached it, add them to your Matomo reports,
undo it if you change your mind.

## Description

A goal in Matomo counts from the moment you create it. Create it today, and the last months stay empty, although Matomo
still has the visits that reached it. Feinwerk Retroactive Goals searches these visits and adds the missing conversions.

- **Preview first:** a chart of the conversions over time, the number of visits, the revenue and ten examples. Nothing is changed until
  you decide to add them.
- **Matches like Matomo:** the same rules as for new visits (contains, is exactly, regular expression, upper and lower
  case), once per visit or several times, with the goal's revenue or the event value as revenue.
- **Nothing counted twice:** visits and page views that already have a conversion for this goal are left out.
- **Correct reports:** Matomo processes the affected days again, also with segments.
- **Undo:** every run is listed with who started it, when, the goal, the period and the number of conversions. Undo
  removes exactly the conversions of that run.

Works for goals on page URLs, page titles, downloads, links to external websites, events and the visit duration.

**Get started:** *Administration › Websites › Retroactive Goals*, choose a goal and *Show preview*.

Works with Matomo 5 and Matomo 6, in 29 languages: Basque, Bulgarian, Catalan, Chinese (simplified and traditional), Czech,
Danish, Dutch, English, Finnish, French, German, Greek, Hungarian, Indonesian, Italian, Japanese, Korean, Norwegian (Bokmål
and Nynorsk), Polish, Portuguese (Portugal and Brazil), Romanian, Spanish, Swedish, Turkish, Ukrainian and Vietnamese.

**More Plugins for Matomo by Feinwerk:** install [Feinwerk Connector](https://plugins.matomo.org/FeinwerkMarketplaceConnector)
from the Matomo Marketplace to discover, install and update all Feinwerk plugins, free and paid, right in your Matomo.
Documentation: [plugins.feinwerk.io](https://plugins.feinwerk.io/en/plugins/FeinwerkRetroactiveGoals).

## Requirements

- Matomo 5 (5.12 or later), PHP 8.1 or later
- Versions: Matomo 5.12 or later: version 5.x of this plugin, Matomo 6: version 6.x

## Installation

With one click through the Feinwerk connector (**Administration → Feinwerk Plugins → Discover**) or as a ZIP
file, see [Installing plugins](https://plugins.feinwerk.io/en/docs/installing-plugins). To install the ZIP
by hand, copy the folder to `plugins/FeinwerkRetroactiveGoals` and activate it under
**Administration → Plugins → Manage Plugins** or on the command line:

```
./console plugin:activate FeinwerkRetroactiveGoals
```

## Usage

1. Choose **Check** next to a goal in Matomo's list of goals (**Administration → Websites → Goals**): the preview of the
   last 30 days starts at once. After you create a goal, Matomo also offers the check directly. Or open
   **Administration → Websites → Retroactive Goals**.
2. Choose the goal and how far to go back: the last 30, 90, 180 or 365 days, as far back as possible, or your own dates.
   The last 30 days are quick and often enough. You can go further back later, as long as Matomo still has the raw data;
   nothing is counted twice. The page shows the first possible day.
3. Choose **Show preview** and check the result. The chart shows when conversions are missing.
4. Choose **Add conversions**. You can close the page: the work then continues with Matomo's hourly tasks. Afterwards
   Matomo processes the affected days again.
5. If you change your mind, choose **Undo** in the list below.

You need write access to the website for the preview and admin access to add or undo conversions.

## Good to know

- **As far back as the raw data:** if your Matomo deletes old visits, their conversions cannot be added any more, and
  their reports stay as they are. The plugin starts with the first week and the first month whose visits are complete:
  Matomo counts the unique visitors of a week or month from the raw data, so processing an incomplete one again would
  lower them for good. If visits or reports are missing in between, the days of that week, month or year are left out,
  and the preview names them.
- **Matomo deletes old raw data regularly?** Then the days that are to be deleted within the next three days cannot be
  chosen any more. After a run the hourly tasks process the affected reports again right away, also without a cron job:
  once the raw data is gone, Matomo cannot do that any more. This includes reports with saved segments. Keep the plugin
  active until then, usually for a few hours. Before you switch this deletion on or shorten the storage time later, run
  `core:archive` once. It leaves out segments that Matomo only processes in real time: open the reports of the days,
  weeks and months you have added conversions to with each of these segments. Without access to the console, open these
  reports without a segment and with all other saved segments too.
- **Undo needs the raw data too:** once Matomo has deleted visits or reports of these days, their conversions stay in the
  reports, and the result names the days. If that is true for all days of a run, it cannot be undone any more.
- **After a change of the website's time zone:** Matomo keeps the earlier reports as they are, made of days in the old time
  zone. On small websites their visits may not match the raw data any more; new previews can then leave out days up to the change.
  After an undo Matomo processes the days of that run again in the new time zone, so their number of visits can move a little.
- **Best until today:** if the period ends earlier, visits between its last day and the day you created the goal stay
  without conversions, which looks like a gap in the reports.
- **At most 400 days at once.** For a longer time start several previews.
- **Channels can differ:** for new conversions Matomo takes the channel from a cookie in the visitor's browser.
  Afterwards only the channel of the visit is known. For direct entries the plugin uses the visitor's last earlier visit
  with a channel, up to six months back.
- **The overall conversion rate changes too:** visits with an added conversion count as converted visits.
- **Removed URL parameters:** Matomo does not store the parameters you excluded, so a goal that looks for one finds nothing.
- **Visit duration:** as Matomo does it, the time from the first action of a visit to a later one counts (a page view, an event, a download).
  Time spent reading the last page is not part of it, also when the visits log shows a longer visit.
- **Not possible:** goals triggered by your own tracking code leave no trace in earlier visits. Ecommerce orders are
  not part of the plugin.

## FAQ

**Does the preview change my data?**
No. It only reads the visits Matomo has already recorded. Conversions are added when you choose "Add conversions".
A preview you do nothing with is deleted after 7 days.

**How far back can I go?**
As far back as your Matomo still has all visits of a week and a month. The page shows the first possible day. If your
Matomo deletes old visits, for example after 180 days, conversions from before that time cannot be added.

**Can I take it back?**
Yes, every run has its own "Undo". It removes exactly the conversions of that run and Matomo processes the affected days
again. This works as long as Matomo still has the visits and reports of these days.

**Can a conversion be counted twice?**
No. Visits that already have a conversion for the goal are left out, also when periods overlap or you run the preview
again. If the goal may convert more than once per visit, the same applies to each action.

**Which goals work?**
Goals on page URLs, page titles, downloads, links to external websites, events and the visit duration. Goals triggered by
your own tracking code and ecommerce orders do not work.

**Do other numbers change as well?**
The conversion rates do: visits with an added conversion now count as converted visits. The numbers of visits, pages and
visitors stay the same.

**How long does it take?**
On our test server, six months with 389,000 visits took 34 seconds for the preview and one minute for adding. Afterwards
Matomo processes the reports of the affected days as usual.

**What happens if I close the page?**
The work continues with Matomo's hourly tasks. When you open the page again, you see the result.

**Does the plugin send data anywhere?**
No visitor data and no reports leave your Matomo. Only your vote goes to Feinwerk, if you answer the question under the
page; you can switch it off.

**Where do I find more Feinwerk plugins?**
Install Feinwerk Connector from the Matomo Marketplace. It lists all Plugins for Matomo by Feinwerk, free and paid, and
installs and updates them with one click.

## Console and API

For long periods or scripts, on the command line:

```
./console feinwerkretroactivegoals:run --idsite=1 --idgoal=3 --start=2026-01-01 --end=2026-03-31
./console feinwerkretroactivegoals:run --idsite=1 --run=7 --add
./console feinwerkretroactivegoals:run --idsite=1 --run=7 --undo
```

A new preview from the command line replaces an earlier one from there for the same goal and period. If that one is still searching, its
command stops, so leave enough time between scheduled calls.

The API does the same step by step (`TOKEN` is your token):

```
api() { curl -s https://matomo.example/index.php -d module=API -d format=json -d token_auth=TOKEN -d idSite=1 -d method=FeinwerkRetroactiveGoals."$@"; }

api getGoals
api getAvailablePeriod
api startPreview -d idGoal=3 -d startDate=2026-01-01 -d endDate=2026-03-31
api continueRun -d idRun=7
api addConversions -d idRun=7
api undoRun -d idRun=7
```

| Method | Access | Purpose |
|---|---|---|
| `getGoals` | write | the goals, and for each whether it can be calculated |
| `getAvailablePeriod` | write | first and last possible day |
| `startPreview` | write | starts a preview |
| `continueRun` | write, for adding and undoing admin | works for a few seconds; call it until `is_working` is `false` or `error` is set |
| `getRun`, `getRuns` | write | status and result of one run, or a list of all |
| `addConversions` | admin | adds what the preview found |
| `undoRun` | admin | removes the conversions of a run |
| `deletePreview` | write | discards a preview |

Each method's docblock in `API.php` lists every parameter and the fields of the result.

## Feedback and support

Below the page you can tell us whether it shows what you expect (thumbs up or down). Your Matomo server sends the
answer to Feinwerk together with the plugin and Matomo version, the browser family and version and the language of
Matomo, nothing about you, your website or your visitors. To switch it off, add to `config/config.ini.php`:

```
[FeinwerkRetroactiveGoals]
feedback = 0
```

With `enable_internet_features = 0` in Matomo's `[General]` section nothing is sent either, and the question is not
shown. "Support" opens the Feinwerk contact form in a new tab.

## Tips from Feinwerk

One line under the plugin's page shows a short tip on another Feinwerk offer, for example Feinwerk Campaigns or Matomo
hosting. Only users with admin access to at least one website and super users see it. A tip for a Feinwerk plugin you
already have is not shown, and "×" hides a tip for 30 days in your browser. The tip for a paid plugin names its free trial
if your Matomo can start one. Nothing is loaded from outside and nothing
is sent. Links to feinwerk.io pages carry only the campaign parameters `mtm_campaign`, `mtm_source` and `mtm_content`.
To switch the tips off, add to `config/config.ini.php`:

```
[FeinwerkRetroactiveGoals]
promotions = 0
```

The same line in the section `[FeinwerkMarketplaceConnector]` switches them off for all Feinwerk plugins.

## Installing the Feinwerk Connector

The free Feinwerk Connector installs and updates Feinwerk plugins inside Matomo. This plugin works without it. While it
is not active, super users find the entry "Install Feinwerk Connector" under "Feinwerk Plugins" in the administration: one
click installs it from the Matomo Marketplace, after Matomo has asked for your password. Nothing is installed without
that click. To hide the entry, add to `config/config.ini.php`:

```
[FeinwerkRetroactiveGoals]
connector_installer = 0
```

The same line in the section `[FeinwerkMarketplaceConnector]` hides it for all Feinwerk plugins.

## License

GPL v3 or later, see `LICENSE`.

## Author

Peter Boehlke, [Feinwerk.io](https://feinwerk.io) · support@feinwerk.io
