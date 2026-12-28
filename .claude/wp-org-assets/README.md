# WordPress.org アセットのソース

`banner.html` がバナーの編集用ソース。ブランドの決まりは [brand.md](brand.md) を参照。アイコンは `.wordpress-org/icon.svg` を直接編集する（バナーにも同じ盾を埋め込んでいるので、変えたら両方直す）。

## バナーの作り直し

macOS、Chrome、ImageMagick が必要。書体を Google Fonts から読むので、ネットワークにつながった状態で実行する。

```bash
cd .claude/wp-org-assets
CHROME="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
# 高さを 500 ちょうどにすると下端が欠けることがあるので、大きめに撮って切り出す
"$CHROME" --headless --disable-gpu --hide-scrollbars --force-device-scale-factor=1 \
  --virtual-time-budget=5000 --window-size=1544,700 \
  --screenshot=/tmp/banner.png "file://$PWD/banner.html"
magick /tmp/banner.png -crop 1544x500+0+0 +repage -background white -flatten -quality 92 ../../.wordpress-org/banner-1544x500.jpg
# 772x250 は必ず 1544x500 を縮小して作る
magick ../../.wordpress-org/banner-1544x500.jpg -resize 772x250 -quality 92 ../../.wordpress-org/banner-772x250.jpg
```
