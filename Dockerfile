FROM php:8.2-apache

# Cài driver MySQL (PDO + mysqli) và chứng chỉ CA (hỗ trợ SSL cho TiDB Cloud / Aiven)
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates tzdata \
    && docker-php-ext-install pdo_mysql mysqli \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Thiết lập múi giờ Việt Nam & cấu hình PHP an toàn cho môi trường production
ENV TZ=Asia/Ho_Chi_Minh
RUN printf "date.timezone = Asia/Ho_Chi_Minh\ndisplay_errors = Off\nlog_errors = On\nerror_log = /proc/self/fd/2\nupload_max_filesize = 10M\npost_max_size = 12M\n" \
    > /usr/local/etc/php/conf.d/dubatu.ini

# Cấu hình Apache đọc .htaccess và tắt cảnh báo ServerName
RUN echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername \
    && sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . /var/www/html/

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

# Tự động lắng nghe đúng biến $PORT của Render / Railway / Koyeb (idempotent khi restart)
CMD ["sh", "-c", "PORT=${PORT:-80}; sed -ri \"s/^Listen [0-9]+/Listen ${PORT}/\" /etc/apache2/ports.conf; sed -ri \"s/<VirtualHost \\*:[0-9]+>/<VirtualHost *:${PORT}>/\" /etc/apache2/sites-available/000-default.conf; exec apache2-foreground"]
