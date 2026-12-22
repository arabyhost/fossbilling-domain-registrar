# ArabyHost domain registrar for FOSSBilling

**Version 0.9.0, beta.** Every function is tested against the ArabyHost API, but those tests use stand-ins for FOSSBilling's own classes: it has not yet been confirmed on a live FOSSBilling installation. Try it with one name before you sell with it, and tell us what you find: support@arabyhost.com.

Sell domain names from FOSSBilling and pay for them from one prepaid balance, in Egyptian pounds or US dollars.

The module connects FOSSBilling to an [ArabyHost domain reseller account](https://arabyhost.com/en/domain-reseller/). When your client pays an order, FOSSBilling registers, transfers or renews the name, and its price is taken from your balance. There is no monthly fee.

- Setup guide: [English](https://arabyhost.com/en/guides/fossbilling-domain-registrar/) · [العربية](https://arabyhost.com/guides/fossbilling-domain-registrar/)
- The API behind it: https://arabyhost.com/en/domain-reseller/docs/

## Needs

- FOSSBilling 0.8.0 or later
- A reseller account and an API key from its Domain API page. Hold the key to the IP address of your FOSSBilling server there.

## Install

1. Copy the `library` folder of this package into the root folder of FOSSBilling.
2. In the admin area, open **Domain Registration**, then the **New Domain Registrar** tab, and install **ArabyHost** from the available registrars.
3. In the **Registrars** tab, edit ArabyHost and paste the API key.
4. In **Top Level Domains**, choose ArabyHost as the registrar of each extension you want to sell and set its prices.

Your own cost of every extension is in your ArabyHost panel and in `GET /prices` of the API.

## What it does

| In FOSSBilling | Works |
|---|---|
| Register, transfer, renew | yes |
| Availability check, transfer check | yes |
| Nameservers | yes, up to 4 |
| Owner details | yes |
| Lock and transfer (EPP) code | yes |
| WHOIS privacy | yes, at no cost, on for every new name unless you turn that off |
| Sync of dates, lock and privacy | yes |
| Deleting a name, premium names | no |

National extensions such as .eg and .sa are not sold.

## Good to know

- **A timeout never costs you twice.** Every purchase carries its own id. When an answer is lost, activate or renew the same order again: the API gives back the first purchase.
- **"The registry has not answered yet"** means the purchase is waiting. It is settled within about 20 minutes; run the order again then.
- **Test mode buys nothing.** ArabyHost has no test registry, so while FOSSBilling's test mode is on the module refuses purchases instead of spending real money.
- **Unlocking a name** gives out its transfer code at the registry, so the name can be moved from that moment. Lock it again if it stays.
- **Your clients never read about your balance or your key** in an error. The full reason is in FOSSBilling's log, without owner details or transfer codes.
- ICANN wants the owner's email confirmed within 15 days. ArabyHost emails the owner one link, naming your company.

## Tests

The functions are tested against the API's own code with a pretend registry behind it. `tests/stubs.php` holds small stand-ins for the FOSSBilling and Symfony classes the module uses.

## Licence

MIT. FOSSBilling is an open source project of its own; this module is made by ArabyHost, not by the FOSSBilling team.
