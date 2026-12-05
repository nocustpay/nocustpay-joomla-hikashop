# NoCustPay for HikaShop

## Description

Accept crypto payments (USDT, USDC, ETH, BTC) in HikaShop through NoCustPay. Customers pay on the NoCustPay checkout, and the order is confirmed once NoCustPay confirms the payment. New versions show up in Joomla's update manager. You can test everything in sandbox mode first.

## Requirements

- HikaShop 6.x on Joomla 5.4 or 6.2
- PHP 8.1 or newer
- A NoCustPay account with an API key (`payments:read` and `payments:write`) and a webhook signing secret

## Installation

1. Download `hikashop-<version>.zip` from the [latest release](https://github.com/nocustpay/nocustpay-joomla-hikashop/releases/latest). It is ready to install, with nothing to build; the "Source code" archives are not.
2. In Joomla, open **System > Install > Extensions** and upload the zip.
3. Enable the plugin under **System > Plugins** (group `hikashoppayment`).
4. Open **HikaShop > System > Payment methods > New > NoCustPay Crypto**, paste your API key and webhook signing secret from the NoCustPay dashboard and save.
