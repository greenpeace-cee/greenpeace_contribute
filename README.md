# greenpeace_contribute

Managed entities for contribution-related CustomFields, and a Contribution
activity for contributions in every status.

## Requirements

* PHP 8.5+
* CiviCRM 6.21+
* CiviBanking (`org.project60.banking`)
* The option group `contact_channel` of the Contract extension
  (`de.systopia.contract`). Without it, the `channel` field is only created once
  Contract is installed.

## Custom fields

The custom group `contribution_information` extends contributions. Its table is
`civicrm_value_contribution_information`. Reports and SQL tasks read it
directly, so table and column names must not change.

* Bank accounts (CiviBanking bank account IDs): `from_ba` (donor), `to_ba` and
  `refund_account` (contact 1, the organization)
* Refunds: `cancellation_costs`, `refund_amount`, `refund_references`
* SMS donations: `billing_operator` (option group `billing_operator`), `keyword`
* Direct dialog: `channel`, `dialoger`, `contribution_file`, `contract_number`

The fields can be managed through API4 (`contribution_information.<field>`).

Bank account autocompletes show the IBAN and the owner. On the contribution form
of a contact, the donor's bank account field only offers that contact's
accounts.

Users with "access CiviContribute" can read the bank accounts and IBANs of the
contacts they may see, e.g. in these autocompletes and in SearchKit. If
CiviBanking declares other API4 permissions for them, those apply instead.

## Contribution activities

Core creates a Contribution activity only for completed contributions. This
extension creates and updates it for contributions in every status. Pending and
In Progress contributions get a scheduled activity, all others a completed one.
The extension adds no activity for test and template contributions. Core still
adds one when they are completed.

## Development

Run the tests in a buildkit environment:

```bash
CIVICRM_UF=UnitTests phpunit9
```
