# mmdvmhost-dashboard

Dashboard web ligero en PHP para [MMDVMHost](https://github.com/g4klx/MMDVM-Host). Lee el log de MMDVMHost o, de forma opcional, el JSON que publican por MQTT las versiones nuevas.

## Funciones
- Panel estilo LCD con datos de la estación, frecuencias, firmware de la MMDVM, temperatura y modos
- Indicadores RX/TX e idioma español o inglés
- Transmisión en curso, actividad local por RF y últimas estaciones escuchadas
- DMR, D-Star, YSF, P25, NXDN y M17, con enlace a QRZ
- Adaptado a móvil, sin frameworks ni dependencias externas

## Requisitos
- PHP 7.4 u 8.x (CGI o FPM) y un servidor web (lighttpd, nginx o Apache)
- Acceso de lectura a `MMDVM.ini` y a los logs
- Solo para MQTT: `mosquitto-clients` y un broker

## Instalación
Ejemplo para Debian, Raspberry Pi OS y Ubuntu, con MMDVMHost ya funcionando en el mismo equipo.

```bash
sudo apt update
sudo apt install git lighttpd php-cgi
sudo git clone https://github.com/hp3icc/mmdvmhost-dashboard.git /var/www/dashboard
sudo sed -i 's|^server.document-root.*|server.document-root = "/var/www/dashboard"|' /etc/lighttpd/lighttpd.conf
sudo lighty-enable-mod fastcgi fastcgi-php
sudo systemctl restart lighttpd
```

El cambio de raíz reemplaza la página que lighttpd estuviera sirviendo. Abre `http://IP-del-equipo/`.

El usuario del servidor web (`www-data`) debe poder leer `MMDVM.ini` y los logs.

Para actualizar:
```bash
sudo git -C /var/www/dashboard pull
```

## Configuración
Se usan variables de entorno. Para definirlas en lighttpd, ejecuta `sudo systemctl edit lighttpd` y añade las que necesites, con las rutas de tu instalación:

```ini
[Service]
Environment=DASH_LANGUAGE=ES
Environment=DASH_INI=/etc/MMDVM.ini
Environment=DASH_LOGDIR=/var/log/mmdvm
Environment=DASH_LOGPREFIX=MMDVM
```

Después ejecuta `sudo systemctl restart lighttpd`.

| Variable | Valor por defecto | Uso |
|---|---|---|
| `DASH_SOURCE` | `log` | `log` o `mqtt` |
| `DASH_LANGUAGE` | `ES` | Idioma predeterminado: `ES` o `EN`. Cada usuario puede cambiarlo con el botón |
| `DASH_INI` | `/opt/MMDVMHost/MMDVM.ini` | Configuración de MMDVMHost |
| `DASH_LOGDIR` | `/var/log/mmdvmh` | Carpeta de logs |
| `DASH_LOGPREFIX` | `MMDVMH` | Prefijo de los logs (`FileRoot`) |
| `DASH_MQTT_FILE` | `/tmp/mmdvm-mqtt.jsonl` | Archivo intermedio de MQTT |
| `DASH_DATADIR` | `/opt/data-files` | Carpeta de los listados `DMRIds.dat` y `NXDN.csv` (para mostrar nombres) |
| `DASH_DMR_FILE` / `DASH_NXDN_CSV` | vacío | Ruta completa de cada listado, si tienen otro nombre o carpeta |
| `DASH_NAMES_HOURS` | `24` | Horas mínimas entre lecturas completas de los listados |
| `MQTT_HOST` / `MQTT_PORT` | `127.0.0.1` / `1883` | Broker |
| `MQTT_TOPIC` | `mmdvm/json` | Tema (`Name` de `[MQTT]` seguido de `/json`) |
| `MQTT_USER` / `MQTT_PASS` | vacío | Solo si el broker pide autenticación |

NXDN usa su propio listado; los demás modos usan el de DMR ID. Si no están en `DASH_DATADIR`, se usan los que indican `[DMR Id Lookup]` y `[NXDN Id Lookup]` en `MMDVM.ini`. El recolector escribe en su registro qué listado cargó o dónde lo buscó.

Los listados se leen completos una sola vez y se releen solo si cambiaron y pasaron `DASH_NAMES_HOURS` horas. Para aplicar un listado nuevo de inmediato, reinicia el recolector; sin recolector, borra los archivos `mmdvm-names-*` de la carpeta temporal.

## RSSI
La columna RSSI muestra el promedio en dBm de lo recibido por RF; el tráfico de red no tiene RSSI. MMDVMHost solo lo registra si `RSSI.dat` contiene datos, y el archivo original está vacío. Para hotspots con MMDVM_HS, cuyo firmware ya entrega dBm, basta con:

```
30 -30
140 -140
141 0
```

La última línea evita mostrar valores falsos si la placa no es un hotspot. Los repetidores necesitan la tabla de su radio (carpeta `RSSI` de MMDVMHost). Si el log indica `Loaded 0 RSSI data mapping points`, la tabla está vacía.

## Horario
Los logs de MMDVMHost se interpretan como UTC; la página muestra la hora local del navegador.

## MQTT (opcional)
Para versiones de MMDVMHost que publican por MQTT en lugar de escribir logs. Este modo es experimental.

1. Instala el broker y el cliente: `sudo apt install mosquitto mosquitto-clients`
2. Configura `[MQTT]` en `MMDVM.ini` y `MQTTLevel=1` en `[Log]`.
3. Crea `/etc/systemd/system/mmdvm-dashboard-mqtt.service`:

```ini
[Unit]
Description=Recolector MQTT del dashboard MMDVMHost
After=network.target mosquitto.service

[Service]
User=www-data
RuntimeDirectory=mmdvm-dashboard
Environment=DASH_MQTT_FILE=/run/mmdvm-dashboard/mqtt.jsonl
ExecStart=/bin/sh /var/www/dashboard/mqtt-collector.sh
Restart=always

[Install]
WantedBy=multi-user.target
```

4. Activa el servicio: `sudo systemctl enable --now mmdvm-dashboard-mqtt`
5. En `sudo systemctl edit lighttpd`, añade bajo `[Service]` las líneas `Environment=DASH_SOURCE=mqtt` y `Environment=DASH_MQTT_FILE=/run/mmdvm-dashboard/mqtt.jsonl`, y reinicia lighttpd.

## Actualización en vivo (recomendado)
El recolector es un proceso permanente que lee solo las líneas nuevas del log y envía los datos ya listos al navegador. PHP se usa únicamente al abrir la página, así que el consumo es mínimo y la actividad se ve casi al instante. Si no está disponible, la página consulta `api.php` cada 5 segundos. El pie de la página indica cuál de los dos modos está en uso.

1. Copia la configuración de lighttpd y actívala:
```bash
sudo cp /var/www/dashboard/live.conf /etc/lighttpd/conf-available/99-mmdvm-live.conf
sudo lighty-enable-mod mmdvm-live
sudo systemctl restart lighttpd
```
2. Crea `/etc/systemd/system/mmdvm-dashboard-live.service`:
```ini
[Unit]
Description=Recolector en vivo del dashboard MMDVMHost
After=network.target

[Service]
User=www-data
Environment=DASH_INI=/etc/MMDVM.ini
Environment=DASH_LOGDIR=/var/log/mmdvm
Environment=DASH_LOGPREFIX=MMDVM
ExecStart=/usr/bin/python3 /var/www/dashboard/live-collector.py
Restart=always

[Install]
WantedBy=multi-user.target
```
3. Actívalo: `sudo systemctl enable --now mmdvm-dashboard-live`

El recolector necesita las mismas variables `DASH_*` que el dashboard, definidas en su propio servicio, y permiso de lectura sobre `MMDVM.ini`, los logs y los listados. Escucha solo en `127.0.0.1:8765`; lighttpd lo publica en `/live/`. Se puede cambiar el puerto con `DASH_LIVE_PORT`, y en tal caso hay que editar también `live.conf`. Para comprobar los datos que envía, abre `/live/state`.

## SFR (repetidor DMR de una sola frecuencia)
Con firmware MMDVM_HS 1.7.0 o superior (el que anuncia `SFR`), en simplex y con DMR activo, junto a «Simplex» aparece el indicador **SFR**: oscuro si está activado y rojo mientras repite. Requiere un MMDVMHost que entienda `SFR=` en `[DMR]`.

Para cambiarlo desde la página, define una contraseña en el recolector. Sin ella solo se ve el estado.

| Variable | Valor por defecto | Uso |
|---|---|---|
| `DASH_CONTROL_PASS` | vacío | Contraseña para activar o apagar el SFR. Vacío: sin control |
| `DASH_RESTART_CMD` | `pkill -x MMDVMHost` | Orden que reinicia MMDVMHost, que solo lee `MMDVM.ini` al arrancar |

El recolector debe poder escribir `MMDVM.ini` y su carpeta, y ejecutar esa orden. El cambio se rechaza si hay una transmisión en curso. La elección se guarda en `DASH_DATADIR/sfr.conf`, junto al valor de `SFR_DMR`, para los contenedores que rehacen `MMDVM.ini` en cada arranque.

## Seguridad
Salvo el interruptor del SFR, si se define su contraseña, el dashboard es de solo lectura. No tiene inicio de sesión y muestra indicativos y frecuencias. No publica las contraseñas de `MMDVM.ini`. Protégelo si lo expones a Internet: por HTTP la contraseña de control viaja sin cifrar.

## Autor
HP3ICC