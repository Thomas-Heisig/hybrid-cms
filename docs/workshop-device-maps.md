# Automatische Karten-App-Empfehlung

Die Geräteerkennung findet ausschließlich im Browser statt. Auf iPhones und iPads (auch iPadOS im Desktopmodus) steht Apple Karten zuerst und ist als empfohlen gekennzeichnet. Bei Android wird Google Maps empfohlen. Am Desktop bleiben alle drei Anbieter zur Wahl. Die anderen Karten-Links bleiben sichtbar; JavaScript ist nicht erforderlich, um sie zu verwenden. Die Seite öffnet nichts automatisch und ermittelt dadurch keine Geräte-Position. Erst beim Anklicken wird der öffentliche Zielpunkt bzw. die Zielsuche an die Karten-App/Website übergeben.

Test: `node tests/workshop-device-maps.cjs`.