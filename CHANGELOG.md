# CHANGELOG

## UNRELEASE

- **Fix** : Fixed HiPay API passwords being written in clear text to the HiPay log files by the server access check
- **Fix** : Updated HiPay PHP SDK to 2.24.2, which hardens the notification signature verification
- **Add** : Added Twint payment method

## 3.6.0

- **Add** : Added Google Pay payment method

## 3.5.0

- **Fix** : Change `Przelewy24` to `Blik / Przelewy24`
- **Fix** : Fixed One Click issue
- **Add** : Added Bizum payment method
- **Add** : Added Bancomat Pay payment method

## 3.4.0

- **Add** : Renamed plugin base class from `HiPayPaymentPlugin` to `HiPayPayments` to match the technical name required by the Shopware Store

## 3.3.2

- **Fix** : Force Apple Pay to hostedFields (not yet available on hostedPage)
- **Fix** : Fixed some issues related to Shopware Store submission

## 3.3.1

- **Fix** : Fixed Complete payment button on mobile
- **Fix** : Removed Apple Pay from Android devices

## 3.3.0

- **Fix** : Fixed currency error on install
- **Fix** : Fixed empty description error for non-product line items
- **Fix** : Fixed an issue related to card network filtering
- **Fix** : Fixed MyBank redirects cancellations to accept_url
- **Fix** : Fixed currency error on install
- **Fix** : Fixed empty description error for non-product line items
- **Fix** : Fixed capture and cancel button colors on the admin order detail page.
- **Fix** : Fixed issues related to Configuration buttons for applepay/paypal
- **Add** : Added Apple Pay MultiBrowser
- **Fix** : Remove Klarna from APMs list

## 3.2.0

- **Fix** : Fixed some unit tests/ phpstan
- **Fix** : Fixed shipping address for Paypal v2

## 3.1.0

- **Add** : Added support for Shopware version **6.7**
- **Add** : Added new HiPay logo
- **Fix** : Fixed country list for *Alma* payment methods
- **Fix** : Fixed duplicate labels in rule builder panel
- **Fix** : Fixed PayPal button when *Terms Of Conditions* are not accepted
- **Fix** : Fixed HiPay orders issue about IP address of customers behind proxies

## 3.0.3

- **Fix** : Fixed the partial refund issue when one or more items were selected.

## 3.0.2

- **Fix** : Fixed the missing save button in the order detail view when the order was not created using HiPay.
- **Fix** : Fixed missing status update for orders with multiple transactions

## 3.0.1

- **Fix** : Fixed store context in whole HiPay module
- **Fix** : Fixed code base according to code audit

## 3.0.0

- **BREAKING CHANGE** : Added support for Shopware version **6.6**

> :warning: This version is not compatible with Shopware version **6.5**

## 2.3.1

- **Fix** : Fixed the missing save button in the order detail view when the order was not created using HiPay.
- **Fix** : Fixed missing status update for orders with multiple transactions

## 2.3.0

- **Add** : Added **Klarna** payment method
- **Fix** : Fixed notification flow on transactions with **Sepa Direct Debit** payment method
- **Fix** : Fixed **Sepa Direct Debit** logo

## 2.2.0

- **Add** : Add PayPal v2
- **Fix** : Fixed getter method to recover Shopware version
- **Fix** : Fixed technical name for payment methods to prepare Shopware version **6.7**

## 2.1.0

- **Add** : Added new payment means
  - ApplePay
  - Alma 3x
  - Alma 4x

## 2.0.3

- **Fixed** : Fixed Shopware migration when reinstalling HiPay module

## 2.0.2

- **Fixed** : Fixed german translation

## 2.0.1

- **Fixed** :  Fixed MySQL migration script

## 2.0.0

- **BREAKING CHANGE** : Added support for Shopware version **6.5**

> :warning: This version is not compatible with Shopware version **6.4**

## 1.1.1

- **Fixed** :  Fixed PHP SDK version

## 1.1.0

- **Add** : Add cancel button option to hosted page
- **Add** : Update Giropay Logo
- **Fixed** :  Add `iDeal` bank choice when submitting checkout

## 1.0.3

- **Fix** : Fixed Database definition

## 1.0.2

- **Fix** : Fixed `Sofort` authorized country list

## 1.0.1

- **Fix** : Load config form sdk json directly

## 1.0.0

- **Add** : Added downloading technical logs feature
- **Add** : Added One clic payment for credit cards
- **Add** : Added order cancellation
- **Add** : Added Sofort payment method
- **Add** : Added Ideal payment method
- **Add** : Added MBway payment method
- **Add** : Added Multibanco payment method
- **Add** : Added Bancontact (BCMC via PPRO) payment method

## 0.0.1

- **Add** : Added HiPay notification system
- **Add** : Added refund and capture features
- **Add** : Added credit card payment implementation with hosted fields and hosted page
- **New** : Official version of HiPay Shopware plugin
