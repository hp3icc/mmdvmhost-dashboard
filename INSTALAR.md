# Integración en tu imagen

Copia la carpeta `dashboard/` junto al Dockerfile.

## Dockerfile
1. Borra el bloque "MMDVMHost - Dashboard WebSocket" (el `git clone` y sus `sed`).
2. Cambia la ruta del `sed` de `server.document-root` a `/var/www/dashboard`.
3. Añade:

```dockerfile
COPY dashboard /var/www/dashboard
RUN chmod +x /var/www/dashboard/mqtt-collector.sh
```

4. Comprueba que lighttpd tenga `index.php` en `index-file.names`; si no, añade:

```dockerfile
RUN echo 'index-file.names += ( "index.php" )' >> /etc/lighttpd/lighttpd.conf
```

## entrypoint
Reemplaza el bloque de `logtailer.py` (dentro de `DASHBOARD == true`) por:

```bash
if [[ "${DASH_SOURCE,,}" == "mqtt" ]] && ! pgrep -f mqtt-collector.sh >/dev/null; then
  /var/www/dashboard/mqtt-collector.sh &
fi
```

Deja el arranque de lighttpd como está. En la lista `PROCESOS`, cambia `logtailer.py` por `mqtt-collector.sh`.

## docker-compose.yml
Quita `- 5678:5678/tcp` (ya no hay WebSocket). Para MQTT añade `- DASH_SOURCE=mqtt`.

## MQTT
Requiere compilar MMDVMHost desde la rama `master` (la tuya actual usa log) y
configurar `[MQTT]` y `[Log] MQTTLevel=1` en MMDVM.ini. Esa versión también
cambia la configuración de pantallas y gateways: revísalo antes de migrar.

## PHP moderno
El código sirve en PHP 7.4 y 8.x. Para pasar a PHP 8 hay que subir la base de
Alpine y renombrar los paquetes `php7-*` y `php-cgi7`; hazlo como un paso aparte.
