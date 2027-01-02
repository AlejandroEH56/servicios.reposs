# Decisión IAM aplicada en desarrollo

Actualizado el 1 de enero de 2027. El responsable funcional es el solicitante @AlejandroEH56. Las pruebas reales del proveedor quedaron registradas en SPIKE_OIDC_CIERRE_B09.md con los plazos vigentes en ese momento.

El grupo Microsoft autorizado activa automáticamente una identidad nueva o PENDIENTE. Sólo ACTIVA permite acceso. SUSPENDIDA y DESACTIVADA se rechazan incluso si Microsoft confirma pertenencia al grupo; la pertenencia no elimina una revocación local. `iam:state {identity} {state} --reason={code} --env=operator` implementa ACTIVA → SUSPENDIDA/DESACTIVADA, SUSPENDIDA/DESACTIVADA → PENDIENTE y PENDIENTE → DESACTIVADA. Exige consola/perfil operacional/owner y audita la transición. No activa directamente: la rehabilitación exige nuevo login y grupo. DESACTIVADA conserva el IdentityId y los históricos como archivo lógico.

La identidad externa se busca exclusivamente por `(proveedor=entra, tid, oid)`. Nunca se vincula una cuenta existente por correo. El solicitante decidió conservar unicidad global del correo normalizado y rechazar colisiones. Un cambio de correo mantiene el mismo IdentityId; si colisiona, toda la transacción se revierte y el login se deniega. Un correo reciclado no autoriza reasignación del vínculo; requiere resolución administrativa. Correo ausente se almacena NULL; dos identidades con correo ausente no se fusionan.

## Duración de sesión desde el 1 de enero de 2027

Con `SESSION_LIFETIME=120`, la comprobación de grupo vence a los 7.200 segundos del login. La actividad no extiende ese plazo. El límite de inactividad es el menor entre 7.200 segundos y `SESSION_LIFETIME` en minutos convertido a segundos. Se mantiene el límite absoluto de ocho horas. `/api/v1/me` comunica el primer vencimiento en `sessionExpiresAt`.

Retirar la membresía en Microsoft puede dejar vigente la sesión hasta dos horas. La prueba histórica a cinco minutos corresponde a la política anterior. Para revocar el acceso de inmediato, suspender también la identidad local. Cada petición protegida comprueba estado y `version_autorizacion`. Las transiciones administrativas incrementan esa versión e invalidan sesiones anteriores aun tras rehabilitación.

La sesión se regenera al login. El logout por POST la invalida y rota CSRF. Angular nunca recibe tokens Microsoft. El callback consume state, nonce y verifier una sola vez.

El adapter usa Authorization Code + PKCE S256, state y nonce; Firebase JWT 7.2.1 valida RS256/JWKS y claims antes de consultar Graph. Las URLs de autoridad se construyen con el tenant configurado y las claves sólo se descargan de Microsoft por HTTPS verificado. El perfil Graph debe devolver el mismo oid validado. El grupo usa `/me/checkMemberGroups` con permiso delegado User.Read. El SDK Graph 3.7.0 instalado se conserva para otras integraciones; su canje original no entregaba una validación explícita de ID token, por lo que el login emplea el adapter REST probado. El spike B09 fue redactado y aceptado expresamente por el responsable.

Fuentes: [Microsoft Authorization Code flow](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow), [Graph checkMemberGroups](https://learn.microsoft.com/en-us/graph/api/directoryobject-checkmembergroups?view=graph-rest-1.0), [Firebase PHP JWT](https://github.com/firebase/php-jwt).

Evidencia reproducible: `tests/Feature/EntraOidcTest.php`, `MicrosoftAuthenticationTest.php`, `phpunit.mysql.xml`. Estas pruebas usan claves y datos sintéticos; no acreditan un login real en el tenant ni la expiración/rotación de la credencial configurada.
