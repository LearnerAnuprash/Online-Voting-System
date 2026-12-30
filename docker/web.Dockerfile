FROM wordpress:php8.3-apache
COPY --from=wordpress:cli-php8.3 /usr/local/bin/wp /usr/local/bin/wp
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-matdan.ini
# Encrypted identity documents live outside the web root.
RUN install -d -o www-data -g www-data -m 700 /var/matdan-private \
 && a2enmod headers >/dev/null
