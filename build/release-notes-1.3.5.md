CWM Scripture 1.3.5 is a security update. It brings CWM Scripture library 1.1.39.

### Security

- **Passage lookups answer only versions the site serves,** and failed lookups are not cached.
- **Text from API.Bible and Bible Brain is escaped before it is shown.**
- **The translations manager sends the API.Bible key and its security token in the request body, not the URL,** so they stay out of server and proxy logs.
- **Provider keys are removed from logged and returned error messages,** and requests that carry a key no longer follow redirects.

### Fixes

- **The tooltip shows a translation's copyright as plain text.**
