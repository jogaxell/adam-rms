# Adding assets

*Assets → New Asset*

![Adding an asset](../images/new-asset.png)

1. **Manufacturer**: choose one, add a new one, or tick *Manufacturer unknown*.
2. **Asset type**: the model. If it isn't there, *Add new type* asks for name, weight, value, rates and category. All assets of a type share these.
3. **Storage location**: where it lives. Set up your shelves under [Locations](../locations.md) first.
4. **Asset tag**: leave it empty for the next free one. How tags look is set under [Asset tags](../business/asset-settings.md#asset-tags).
5. **Quantity**: adds up to 500 of the same at once, each with its own tag and barcode.

After saving there is a link to [print the labels](labels.md).

If a price or value differs for one unit, change it later on [its page](asset-page.md#one-unit).

## Importing a list

*Business settings → Assets → Import*, for many assets at once:

1. *Download a template* and fill it in with Excel or similar. Keep the first row as it is.
2. Use category names exactly as they are listed on the page.
3. Save it as CSV with commas, choose it and press *Import*.

The result lists what was created, and which rows failed and why. Types that don't exist yet are created with it.

> Excel with German settings saves CSV files with semicolons, and the import only accepts commas. LibreOffice lets you choose the separator when saving.
