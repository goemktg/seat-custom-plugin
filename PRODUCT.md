# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

- Primary: a corporation logistics officer at their PC, often beside the EVE client, checking doctrine ships stored in the corp hangar before an op or while restocking.
- Access is granted per corporation through SeAT roles (role filters per corporation); CEOs and directors pass automatically. One permission views, another manages fits.

## Product Purpose

`seat-custom-plugin` is the NIS alliance's own SeAT 5 plugin. This feature checks every assembled ship in a corporation's corp hangar at a chosen staging against the registered doctrine fit that carries exactly the ship's in-game name (and hull), and shows which ships are wrong (missing or extra modules per slot, missing cargo, container contents, fuel/fleet bay quantities), and per fit how many ships are ready out of the number required, how many need fixing, and how many are still missing (to buy, or to rename after the fit). Ships not named after any fit are listed separately, with the exact fit name to rename to when they differ only by case or spacing.

Success: the officer opens the page and immediately sees which hangar ships need fixing and what exactly to change, then sees per-fit shortfall.

## Positioning

Unlike generic SeAT fitting plugins (which check pilot skills against fits), this checks the physical ships in the corp hangar, using SeAT's already-synced corporation assets and SDE dogma data, with no extra ESI tokens.

## Operating Context

- Runs inside SeAT 5 (Laravel, AdminLTE/Bootstrap 4 theme, Blade views) at seat.nisuwaz.com, deployed via `SEAT_PLUGINS` in the Portainer stack.
- Fits are managed (add, edit, delete) on SeAT itself, per corporation. Stagings are chosen on the page. Required ship counts are per fit and staging.
- Ships of interest include capitals with variant loadouts (e.g. Zirnitra fits that differ only by container/bay contents) and abyssal modules. Each variant carries its own name, and ships are named after the variant they should match.

## Capabilities and Constraints

- UI copy: English only.
- Corp hangar items sit under the corporation office (`OfficeFolder`) at the staging, flags `CorpSAG1..7`.
- Hangar Check compares by exact type id: a same-stat variant with another type id is a different item and counts as missing. A refit fitted in place of the cargo item (or the reverse) is the same type id and stays an accepted difference.
- Deleting a fit is a hard delete; created/updated-by is recorded.
- Within a corporation a fit name is unique per doctrine and per hull, compared ignoring upper and lower case and accents, so each hangar ship is compared with at most one fit.
- Hangar Check lists what is still to get for all fits together as "name quantity" lines with a one-click copy, and shows each ship's number from its name (`<fit name> | <number>`, e.g. `Napoc D | 10`) with its division so each can be found, flagging the same number on several ships of one fit as a duplicate. Both come from the synced corporation assets; there is no new table or permission.
- A manual stock ledger per fit and staging (Purchase +, Loss −, Adjust ±) sits beside the hangar count in Hangar Check: stock is the sum of the records, shown with how many ships the ledger counts outside the hangar. Records are dated up to today (UTC), can be deleted but not edited, and keep who recorded them. Negative stock is allowed and flagged. Deleting a fit deletes its records; a staging with records cannot be deleted. The same corporation permission records and views.
- My Stock (Inventory → My Stock) is a personal page, open to every signed-in SeAT user: fit lines of their own (EFT) or pointing at corporation fits they may view, each with the user's own wanted number, counted against the assembled ships and loose parts of the characters linked to their account, in the systems they choose (optionally also where each character is now). It lists what is still to get (copyable) and the capital hulls the account holds. A corporation hangar division can be taken off what is still to get when the user holds SeAT's corporation asset permission. Characters removed from the account are not counted. Deleting a corporation fit deletes the personal lines pointing at it; moving a fit moves them.
- Fuel (Inventory → Fuel) shows a corporation's structures from SeAT's synced data: when each runs out of fuel, how much to add to reach 61 days (Metenox drills by the time missing; other structures from the burn rate of their fuel bay), and a stock of fuel blocks and magmatic gas per system against twice one refill. It needs SeAT's corporation structure permission; the numbers read from corporation assets (fuel bays, hangar stock, the reserve) also need the corporation asset permission. Which systems count corporation hangars, and where the reserve lies, is chosen on the page per corporation (people holding both permissions); other systems count the fuel of the viewer's own linked characters. "I added fuel" notes a refill; it is settled when a later SeAT refresh shows an expiry at least an hour later, dropped when data made 30 minutes after the click shows no gain, or after two days.
- The separate eve_helper tool stays as is; no data is migrated from it.

## Evidence on Hand

- Real doctrine examples: Zirnitra variants and an Archon fit (from the owner's eve_helper). No hangar data has been captured yet; mock data must be labeled as such.

## Product Principles

1. Problems first: the ship that needs fixing outranks the healthy count.
2. Say exactly what to change: module names, slot, and quantity, not just a status.
3. Look native to SeAT: an officer should not notice where SeAT ends and the plugin begins.
4. Corporation boundaries are absolute: never show or edit another corporation's data.
