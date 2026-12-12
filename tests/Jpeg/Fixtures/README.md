# Generated JPEG regression inputs

These images are generated from deterministic pixel formulae and constant colours;
no photographs, personal data, private keys or external font files are embedded.
`../../../tools/jpeg_generate.py` is the complete generator. The manifest records
SHA-256 and encoder versions. Pillow/libjpeg encodes the main corpus; jpeglib/IJG
encodes separate sequential scans and uncommon sampling factors. The YCCK fixture
starts from known CMYK-encoded component samples and changes Adobe's declaration
from 0 to 2, so that the same known samples exercise YCCK interpretation. The
extended fixture appends twenty-four deterministic application bytes to the APP14
segment of an RGB-coded progressive image, as image editors do after the transform.

`../../../tools/validate_jpeg.py` compares quantized coefficients exactly to IJG,
compares decoded samples with explicit IDCT/colour-rounding tolerances and uses
Poppler on full-resolution PDF image cases. Unit tests generate additional minimal
JPEG structures with explicit known coefficients for malformed and boundary cases.

# Entrées JPEG de régression générées

Ces images sont générées depuis des formules de pixels déterministes et des couleurs
constantes. Elles ne contiennent aucune photographie, donnée personnelle, clé privée
ni police externe. `../../../tools/jpeg_generate.py` est le générateur complet. Le
manifeste conserve les SHA-256 et versions des encodeurs. Pillow/libjpeg encode le
corpus principal ; jpeglib/IJG encode les scans séquentiels séparés et les facteurs
d'échantillonnage moins courants. Le fichier YCCK part de composantes CMYK connues
puis remplace la déclaration Adobe 0 par 2 pour tester leur interprétation YCCK. Le
fichier allongé ajoute vingt-quatre octets d'application déterministes au segment APP14
d'une image progressive codée en RGB, comme le font des éditeurs d'images après la
transformation.

`../../../tools/validate_jpeg.py` compare exactement les coefficients quantifiés à
IJG, compare les pixels avec des tolérances explicites de DCT/couleur et utilise
Poppler pour les images PDF à composantes de pleine résolution. Les tests unitaires
génèrent aussi des structures JPEG minimales à coefficients connus pour les cas
malformés et les limites.
