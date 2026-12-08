# Elonara
Elonara Home has a carry layer and a room layer.
Is that right? Room? 
We can stay horizon oriented for now. 


Mobile AR and XR?

## Sites/Domains
We will have elonara social, elonara home, and elonara market.
- social.elonara.com. The social network.
- home.elonara.com. The AR experience.
- market.elonara.com. Member marketplace.
- store.elonara.com. I have store.elonara.com already set up but not as a member marketplace. 
- elonara.com is a wordpress site.
- api.elonara.com

## Databases
### Production
- ljholida_elonara_social
- ljholida_elonara_api

### Dev


## api.elonara.com
Curl Examples

  curl -i -X POST http://api.elonara.local/identity/register \
    -H 'Content-Type: application/json' \
    -d '{"email":"person@example.com","password":"secret-password"}'

  curl -s -X POST http://api.elonara.local/identity/login \
    -H 'Content-Type: application/json' \
    -d '{"email":"person@example.com","password":"secret-password"}'

  curl -i http://api.elonara.local/identity/me \
    -H 'Authorization: Bearer YOUR_TOKEN_HERE'



eof >>
