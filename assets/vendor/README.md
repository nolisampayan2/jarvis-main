# Vendored Markdown dependencies

These browser assets are local, pinned, and are not loaded from a CDN at runtime.

## markdown-it

- Version: 15.0.2
- License: MIT
- Source package: `https://registry.npmjs.org/markdown-it/-/markdown-it-15.0.2.tgz`
- Source archive SHA-256: `3237F5ECAC432F99453E6D8D345B6E4764A22F1781C96E02DC9E89777B9C23C1`
- Local browser bundle SHA-256: `5B75478F5B80FA394A4F8EE64E7F40D6A28B5D366ADA606FC80BEDB846A56FA6`

The current official package is ESM/CJS rather than a standalone browser build. The local browser bundle was generated once with the official `@esbuild/win32-x64` 0.28.2 binary and includes these pinned official runtime packages:

| Package | Version | License | Source archive SHA-256 |
| --- | --- | --- | --- |
| entities | 8.0.0 | BSD-2-Clause | `8E8B16388E19C12FC80F9F75F518A0F83D99428BE6765A38F04C264A078CC25B` |
| linkify-it | 6.0.0 | MIT | `AC32A6D6C7A232DEA3C46F142E1A1527CC04044BCEEF662FB4F6FA13964382C1` |
| mdurl | 2.1.0 | MIT | `23FC27C3D70E776C3AA40EC019C2BE21EF43ED33B73F8476ADA8715C5AABD11D` |
| punycode.js | 2.3.1 | MIT | `8768D89AA6359164220014BA575E1464E3DDFF11BEDFF1CC268E39A21F7324A8` |
| uc.micro | 3.0.0 | MIT | `23A2704905D2F7A773F89C97BE1102A4A2EB3A69B58C0E8C326A649C75552981` |

Temporary bundler package SHA-256: `7286C3611B6F1F4C4D9EC90ADCBC478407FF0D28EAD96567F361D53E67613E19`. The bundler is not part of the application or repository.

## DOMPurify

- Version: 3.4.16
- License: MPL-2.0 OR Apache-2.0
- Source package: `https://registry.npmjs.org/dompurify/-/dompurify-3.4.16.tgz`
- Source archive SHA-256: `D288CED25E6BDA3E5FC76D1FC9BCA899260CF886E005E84F232E686ADA57F1B4`
- Local browser asset SHA-256: `2C90A9B46D6463F26038A29B686E82BC91DE01FDAC9D5229E7CFE3B360134EA2`

Review upstream security advisories and refresh the pinned files, hashes, and licenses together when upgrading.
