# mmdvmhost-dashboard

Dashboard web ligero en PHP para [MMDVMHost](https://github.com/g4klx/MMDVM-Host). Lee el log de MMDVMHost o, de forma opcional, el JSON que publican por MQTT las versiones nuevas.

> **Estado: experimental.** Aún no se ha probado con tráfico real. El modo MQTT, en particular, puede necesitar ajustes en los nombres de los campos JSON.

## Funciones
- Datos de la estación, frecuencias, temperatura de la CPU y modos activos
- Transmisión en curso, actividad local por RF y últimas estaciones escuchadas
- DMR, D-Star, YSF, P25, NXDN y M17, con enlace a QRZ
- Tema claro y oscuro, adaptado a móvil, sin frameworks ni dependencias externas

## Requisitos
- PHP 7.4 u 8.x (CGI o FPM) y un servidor web (lighttpd, nginx o Apache)
- Acceso de lectura a `MMDVM.ini` y a los logs
- Solo para MQTT: `mosquitto-clients` y un broker

## Instalación
```bash
git clone https://github.com/hp3icc/mmdvmhost-dashboard.git /var/www/dashboard
```
Apunta la raíz del servidor web a esa carpeta, con `index.php` como índice.

Prueba rápida sin servidor web:
```bash
php -S 0.0.0.0:8080 -t /var/www/dashboard
```

## Configuración
Se usan variables de entorno, que deben llegar al proceso PHP.

| Variable | Valor por defecto | Uso |
|---|---|---|
| `DASH_SOURCE` | `log` | `log` o `mqtt` |
| `DASH_LENGUAJE` | `ES` | Idioma predeterminado: `ES` o `EN`. Cada usuario puede cambiarlo con el botón |
| `DASH_INI` | `/opt/MMDVMHost/MMDVM.ini` | Configuración de MMDVMHost |
| `DASH_LOGDIR` | `/var/log/mmdvmh` | Carpeta de logs |
| `DASH_LOGPREFIX` | `MMDVMH` | Prefijo de los logs (`FileRoot`) |
| `DASH_MQTT_FILE` | `/tmp/mmdvm-mqtt.jsonl` | Archivo intermedio de MQTT |
| `MQTT_HOST` / `MQTT_PORT` | `127.0.0.1` / `1883` | Broker |
| `MQTT_TOPIC` | `mmdvm/json` | Tema (`Name` de `[MQTT]` seguido de `/json`) |
| `MQTT_USER` / `MQTT_PASS` | vacío | Solo si el broker pide autenticación |

Los logs de MMDVMHost se interpretan como UTC; la página muestra la hora local del navegador.

## Docker (Alpine con lighttpd)
En el Dockerfile, con `git`, `lighttpd` y `php-cgi` ya instalados y FastCGI configurado:
```dockerfile
RUN git clone https://github.com/hp3icc/mmdvmhost-dashboard.git /var/www/dashboard && \
    chmod +x /var/www/dashboard/mqtt-collector.sh && \
    sed -i 's|server.document-root =.*|server.document-root = "/var/www/dashboard"|' /etc/lighttpd/lighttpd.conf && \
    echo 'index-file.names += ( "index.php" )' >> /etc/lighttpd/lighttpd.conf
```
Elimina la instalación y el arranque del dashboard anterior (`logtailer.py`) y el puerto `5678`.

## MQTT
Requiere un MMDVMHost con soporte MQTT, con `[MQTT]` configurado y `MQTTLevel=1` en `[Log]`. Define `DASH_SOURCE=mqtt` y ejecuta el recolector en segundo plano:
```bash
/var/www/dashboard/mqtt-collector.sh &
```

## Seguridad
El dashboard es de solo lectura, no tiene inicio de sesión y muestra indicativos y frecuencias. No publica las contraseñas de `MMDVM.ini`. Protégelo si lo expones a Internet.

## Autor
HP3ICC
