FROM dunglas/frankenphp:php8.3
RUN install-php-extensions pdo_mysql mbstring
WORKDIR /app
COPY . /app
CMD ["sh", "-c", "php bin/migrate.php && exec frankenphp php-server --listen :${PORT:-8080} --root /app/public"]
