# PDF export fonts

The Helvetica metrics and DejaVu Sans regular and bold files are unmodified
from [tc-font-mirror 2.5.0](https://github.com/tecnickcom/tc-font-mirror/tree/2.5.0).
Each family includes its upstream license. Keep the metrics in their original
form, including line endings.

Composer builds the TCPDF 7 font descriptors from these local files after
generating the autoloader. This also runs in the Docker dependency stage.
Run `composer dump-autoload` to regenerate them in an existing checkout.
