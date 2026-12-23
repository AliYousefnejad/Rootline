//! Signing in and out. Users are created on the command line; there is no public registration.
use axum::http::StatusCode;
use loco_rs::prelude::*;
use serde::Deserialize;

use crate::models::users;

#[derive(Deserialize)]
struct SignInParams {
    email: String,
    password: String,
}

#[debug_handler]
async fn form(ViewEngine(v): ViewEngine<TeraView>) -> Result<Response> {
    format::render().view(&v, "sign_in.html", data!({ "failed": false }))
}

#[debug_handler]
async fn sign_in(
    ViewEngine(v): ViewEngine<TeraView>,
    State(ctx): State<AppContext>,
    session: Session,
    Form(params): Form<SignInParams>,
) -> Result<Response> {
    match users::Model::authenticate(&ctx.db, &params.email, &params.password).await? {
        Some(user) => {
            let session = session.renew().set_user_id(user.pid.to_string());
            Ok((session, format::redirect("/")?).into_response())
        }
        None => format::render().status(StatusCode::UNAUTHORIZED).view(
            &v,
            "sign_in.html",
            data!({ "failed": true }),
        ),
    }
}

#[debug_handler]
async fn sign_out(State(_ctx): State<AppContext>, session: Session) -> Result<Response> {
    Ok((session.clear(), format::redirect("/sign-in")?).into_response())
}

pub fn routes() -> Routes {
    Routes::new()
        .add("/sign-in", get(form))
        .add("/sign-in", post(sign_in))
        .add("/sign-out", post(sign_out))
}
