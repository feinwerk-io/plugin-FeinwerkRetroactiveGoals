# Changelog

## 5.3.3

- Installing the Feinwerk Connector: when the download brings no file, the installation stops with a message, and the page shows how to install the
  connector by hand.
- Installing the Feinwerk Connector: a second click waits for the first one instead of starting another installation beside it. Nothing is installed into a linked
  folder or a Git checkout any more, the page shows the steps by hand there.
- The page for installing the Feinwerk Connector is complete in all 29 languages again.

## 5.3.2

- Fixed: when the installation of the Feinwerk Connector stopped halfway, for example because the disk was full, files stayed behind that the page later
  offered to activate. Activated, they could stop all of Matomo. Such files are now removed, and "Activate" only appears when the
  connector's main file is there.
- Installing the Feinwerk Connector: when the installation fails, the page says so and shows Matomo's message, "Try again" and the steps by hand. The focus
  is on the message, so that screen readers start there. The command for the console has a copy button and wraps on phones.

## 5.3.1

- Fixed: with newer MariaDB servers (11.6.2 and later), adding conversions or removing them again could stop with the error "Record has changed since last
  read" when a visitor went on at the same moment. No data was lost, the hourly task finished the work. Such a step is now repeated at once.

## 5.3.0

- New: goals on the visit duration. The conversion belongs to the first action after the visit became long enough, as for new visits.
- Goals that count once per visit: when requests reach Matomo late, or the goal was already reached before the chosen period, the conversion is
  now the one Matomo would have counted.

## 5.2.0

- In 24 more languages, 29 in all, among them Dutch, Polish, Portuguese, Turkish, Japanese and Chinese.
- Requires Matomo 5.12 or later.
- Chart: the current day and weeks or months that are only partly in the period look paler and are named as incomplete, so a low last column
  no longer looks like a drop.
- A new preview also replaces your earlier one for the same goal and period while that one is still searching, for example in another tab.
  That tab then goes on with the new one.
- List of runs: "Show" keeps your choice of the period, for example "Last 90 days", if it stands for the same days.
- When a preview finds nothing, it says how many visits it checked.
- The entry in the menu now stands right after "Goals".
- Goals list: with the column for past conversions, long languages no longer push the list out of its box in smaller windows.
- Phone: the chart stays in place when a column gets the focus.
- Dark mode: the small text in the Feinwerk logo is easier to read.
- Question at the end of the page: after "No, something is wrong" the reply itself links to our contact form; thumbs and links are easier to hit and to see with the keyboard.
- Undoing: clearer texts in English, Spanish and Italian.
- A preview that a newer one has replaced says so when you still try to add its conversions.

## 5.1.0

- Preview: a column chart shows when conversions are missing, per day, week or month; it replaces the long list of weeks.
- "Check" in the list of goals and the link after creating a goal start the preview of the last 30 days at once.
- List of runs: a new preview replaces your earlier one for the same goal and period.
- Question at the end of the page: a shorter reply that also fits on a phone; whoever votes with the keyboard goes on at the support link.

## 5.0.0

- First version: add past conversions to a goal, for goals on page URLs, page titles, downloads, external links and events.
- Choose how far to go back: the last 30, 90, 180 or 365 days, as far back as possible, or your own dates.
- Preview with conversions per week, visits, revenue and examples; it changes nothing.
- Adding runs in the background and Matomo then processes the affected days again.
- List of all runs, each with Undo.
- API methods and a console command for every step.
- One line with a tip on other Feinwerk offers under the page, for admins only; can be switched off.
- Super users can install the free Feinwerk Connector from the administration; the entry can be hidden.
- English, German, French, Spanish and Italian.
