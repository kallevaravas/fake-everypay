FROM php:8.5-apache

LABEL org.opencontainers.image.title="fake-everypay" \
      org.opencontainers.image.description="A local stand-in for EveryPay's payment API v4, for development and tests. No money moves." \
      org.opencontainers.image.source="https://github.com/kallevaravas/fake-everypay" \
      org.opencontainers.image.licenses="MIT"

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/fake-everypay.ini
COPY docker/entrypoint.sh /usr/local/bin/fake-everypay-entrypoint
COPY bin /app/bin
COPY public /app/public
COPY src /app/src

RUN chmod 755 /usr/local/bin/fake-everypay-entrypoint /app/bin/worker \
    && echo "ServerName fake-everypay" > /etc/apache2/conf-enabled/servername.conf \
    && mkdir -p /data \
    && chown www-data:www-data /data

ENV FAKE_EVERYPAY_DATABASE=/data/fake-everypay.sqlite

EXPOSE 80

HEALTHCHECK --interval=10s --timeout=3s --start-period=5s \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/_fake/health") === false ? 1 : 0);'

ENTRYPOINT ["fake-everypay-entrypoint"]
CMD ["apache2-foreground"]
