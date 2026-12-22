FROM dunglas/frankenphp:1-php8.2

RUN install-php-extensions curl mbstring

COPY . /app/public/
WORKDIR /app/public

EXPOSE 80
