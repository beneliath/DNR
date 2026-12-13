        <tr><td align="center" style="padding:24px 14px 0">
            <?php if (isset($footerAction)): ?>
            <table role="presentation" align="center"><tr>
                <td bgcolor="#5146ce" align="center" style="background:#5146ce;border-radius:10px;mso-padding-alt:13px 23px">
                    <a href="<?= $h($header['url']) ?>" style="display:inline-block;color:#fff;font-size:14px;line-height:20px;padding:13px 23px;font-weight:700;text-decoration:none"><?= $h($footerAction) ?></a>
                </td>
            </tr></table>
            <?php endif; ?>
            <?php if (!empty($usesDbip)): ?>
                <p style="margin:14px 0 0;font-size:12px"><a href="https://db-ip.com/" style="color:#5146ce">IP Geolocation by DB-IP</a></p>
            <?php endif; ?>
            <?php if (isset($footerNote)): ?>
                <p style="margin:14px auto 0;color:#606984;font-size:12px;line-height:1.6"><?= $h($footerNote) ?></p>
            <?php endif; ?>
        </td></tr>
        <tr><td align="center" style="padding:30px 8px 2px"><?= renderEmailAsciiFooter() ?></td></tr>
    </table>
    <!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
</body>
</html>
