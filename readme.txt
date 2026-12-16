=== Mentora Remote Zones ===
Contributors: mentorasolutions
Tags: woocommerce, shipping, surcharge, islands, remote areas
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
WC requires at least: 7.9
WC tested up to: 11.2
Stable tag: 1.4.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add a surcharge for deliveries to remote places: small islands, high mountains, rural areas and overseas territories.

== Description ==

Carriers charge extra to deliver where it is hard to get to: small
islands, lagoons, high mountain valleys, villages reachable only by cable
car, overseas territories. WooCommerce has no notion of this, and that
cost comes out of your margin.

Mentora Remote Zones recognises these destinations at checkout and adds a
separate line to the order, so the customer sees why they are paying more
before they pay.

**Why a postcode on its own is not enough**

In Italy the postcode 98050 covers Alicudi, Filicudi, Stromboli, Panarea,
Vulcano, Salina — and some mainland towns too. The plugin compares the
postcode together with the locality, so it surcharges Stromboli and
leaves Patti alone.

Outside Italy other criteria are needed, and all of them are supported:

* exact postcode
* ranges, including alphanumeric ones (PA20-PA49 in the Hebrides)
* prefixes (HS, IM, GY, JE in the United Kingdom)
* regular expressions (in Canada a 0 as the second character of the FSA
  marks a rural area)
* region and country, as a safety net where there is no reliable postal
  system

**Three tiers, your own amounts**

Zones are classified into three tiers: light surcharge, standard remote
zone, hard remote zone. How much to charge is up to you: a fixed amount,
per kilogram, a mix of the two, or a percentage, with a free-over
threshold.

**Destinations that cannot be served**

Some destinations are not expensive, they are unreachable or under
sanctions. The plugin can block checkout for those, with a message that
explains to the customer what is going on. Better not to take an order
you could not ship.

**Local pickup is never surcharged.** Not in any tier, not in any
country.

== External services ==

This plugin connects to the Mentora Remote Zones Data API, hosted at
www.mentoralabs.it/remote-zones/v1/, to download the current list of
remote zones.

**When the connection happens:** in the free version, only when you ask
for it. A new installation contacts nobody at all: the plugin activates
with no zones, and the settings page asks you to press "Download now"
once. From then on it connects again only when you press that button.

In the free version the "Automatic updates" switch is **off** until you
turn it on; the Pro version, which you install after buying a licence,
starts with it on. Switched on, it also lets the plugin refresh by itself
when you change the shop country in WooCommerce, and once a week in the
Pro version. Switched off, the plugin contacts nobody on its own
initiative, in either version.

**What is sent:** the two-letter code of the shop country, as part of the
address of the file being requested. Nothing else: not the address of
your site, not the plugin version, no customer data, no shipping
addresses and no order information. As with any request between two
servers, your server's IP address reaches ours.

The Pro version also sends your licence key, the address of your site and
the plugin version, because a licensed download has to know which site is
asking. That happens only on the licensed route, never on the public one.

**What is received:** the list of remote zones for the requested country
(postcodes, locality names, tier).

If the service cannot be reached the plugin still activates and keeps
working with the rules it already has; you can always import a CSV file
by hand, and rules you write yourself work in every country.

Terms of use: https://www.mentoralabs.it/terms/
Privacy policy: https://www.mentoralabs.it/privacy/

== Where the data comes from ==

Remote zones are reconstructed by us from the official registers of
national postal operators. Every rule carries its own source, which you
can read in the "Recognised zones" tab of the settings page.

Sources used so far, with their conditions:

* **Switzerland** — Amtliches Ortschaftenverzeichnis, Federal Office of
  Topography swisstopo. Open government data: commercial use permitted,
  attribution mandatory.
  © swisstopo
* **Japan** — KEN_ALL, Japan Post. Japan Post does not claim copyright
  over the postal code data and allows free distribution.
* **Norway** — postal code register, Posten Bring AS, published on
  data.norge.no. Contains data under the Norwegian Licence for Open
  Government Data (NLOD) 2.0 distributed by Posten Bring AS
  (https://data.norge.no/nlod/en/2.0). The data has been changed by us:
  we derived delivery zones from it, we do not republish the register.
* **Denmark** — DAGI Postnummerinddeling, Datafordeler. Danish basic
  public data, licensed CC BY 4.0
  (https://creativecommons.org/licenses/by/4.0/), attribution mandatory.
  Contains data from Styrelsen for Dataforsyning og Infrastruktur. The
  data has been changed by us.
* **Malta** — Postal Addressing System, Malta file, Universal Postal Union
  (UPU), from addressing data supplied by **MaltaPost**. Used with the UPU's written permission of 5 November 2026, for both
  the free and the paid version. Source: Universal Postal Union (UPU), Postal
  Addressing System — Malta
  (https://www.upu.int/UPU/media/upu/PostalEntitiesFiles/addressingUnit/mltEn.pdf).
  The addressing data is official information supplied to the UPU by
  MaltaPost. Which Maltese localities carry a remote-area surcharge, and in
  which tier, is our own judgement: the UPU neither provides nor endorses it.
* **United States** — ZCTA to county relationship file, US Census Bureau.
  A work of the United States federal government; the Bureau asks to be
  credited as the source.

Each of these registers tells us which postcodes belong to which place.
What counts as a remote zone, and in which tier, is our own judgement — not
the postal operators', and not the UPU's. None of them endorses this plugin
or is responsible for it.

**Rules that have not been checked against a source are declared, not
hidden.** A rule we have not yet verified carries the "to verify" label
in the zones table, and you can list all of them with the filter. They
work like any other rule; the difference is that we do not yet have a
document that confirms them.

If a zone does not convince you, you can ignore it with one click, and
the surcharge stops applying to that address.

== Frequently Asked Questions ==

= Which countries does the free version cover? =

The free version covers the country your shop is in, that is, domestic
shipping. The Pro version covers every country and adds per-carrier
datasets with a weekly update.

= Is the surcharge added on top of shipping? =

It appears as a separate line in the cart, below shipping. It neither
replaces nor duplicates the shipping methods you already have set up.

= Does it work with the block checkout? =

Yes. The surcharge is recalculated every time the address changes, not
only when the order is placed.

= Is the carrier data official? =

It is normalised from the carriers' public lists and is indicative.
Always check the terms of your own contract: any carrier can move
postcodes between tiers without notice.

= Can I add my own zones? =

Yes, by hand or by importing a CSV. Rules you write yourself work in
every country, in the free version too, and an update of our data never
touches them.

== Screenshots ==

1. The three tiers with their amounts.
2. Checking an address.

== Changelog ==

= 1.4.3 =

* Code comments, and one leftover argument removed from an internal call. Nothing behaves differently, and no setting changes.

= 1.4.2 =
* Wording in this changelog, and one inert hook taken out of the package. Nothing behaves differently, and no setting or data is affected.

= 1.4.1 =
* Pro: the licence library no longer ships two internal documentation files. They were plain files inside the plugin folder, so anyone could read them from your site; nothing else changes, and no setting or data is affected.

= 1.4.0 =
* The CSV export covers the rules you wrote yourself, and the code that could export anything else is no longer in this package.
* Country coverage is no longer narrowed by this plugin: it works with the zones present in your database, wherever they are.
* Clearer wording on the settings page about what this version downloads.
* Pro: a licence answer the plugin cannot read is no longer treated as a refusal. It now keeps working with the last good answer for fourteen days, so a maintenance window on our side cannot stop your updates.

= 1.3.0 =
* The plugin no longer contacts our server when you activate it. It starts with no zones, and the settings page asks you to press "Download now" once.
* Requests to the public endpoint no longer identify your shop: not the address of your site, not the plugin version.
* "Download now" performs the first download when there is nothing to update yet; before, pressing it on an empty install did nothing.
* The settings page no longer shows a download time after an attempt that failed.
* Worldwide coverage and the weekly refresh are now part of the Pro add-on, and the free package no longer carries that code.
* Pro: the "Automatic updates" switch starts on, so a licensed shop keeps being refreshed without having to look for a switch.

= 1.2.0 =
* Pro: UPS United States remote-area dataset, 25,778 postcodes from the carrier's own published surcharge list.
* The settings page now warns when more than one carrier covers the same country, and explains which tier wins.
* Pro: the full catalogue and the carrier datasets are now fetched through the licensed endpoint.
* Faster cart: rules are looked up by the address being priced instead of loading every rule of the country.
* Declares the WooCommerce versions it was measured against: requires 7.9, tested up to 11.2.
* The code for country-wide exclusions and for exporting Mentora datasets is no longer in this package.
* Internal option, table and hook names now use the mrzones_ prefix.

= 1.1.0 =
* Settings now live under the shared "Mentora" menu, with a shortcut under WooCommerce.
* Malta is covered again, by permission of the Universal Postal Union; MaltaPost credited as the source of the data.
* Pro: licence activation, checkout in euro, and a licence check before the weekly sync.
* Uninstall now removes everything the plugin created, in both the free and the Pro package.

= 1.0.0 =
* First release.
